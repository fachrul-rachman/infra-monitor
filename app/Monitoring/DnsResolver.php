<?php

namespace App\Monitoring;

use JsonException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Exception\RuntimeException;
use Symfony\Component\Process\Process;

class DnsResolver
{
    /** @return list<string>|null Null indicates that the DNS time budget expired. */
    public function resolve(string $hostname, float $timeoutSeconds): ?array
    {
        // A subprocess lets the worker bound platform DNS lookup time, including on Windows.
        $lookup = <<<'PHP'
            $name = $argv[1];
            $addresses = [];
            $visited = [];
            for ($depth = 0; $depth < 8 && !isset($visited[$name]); $depth++) {
                $visited[$name] = true;
                $answer = @dns_get_record($name.'.', DNS_A | DNS_AAAA | DNS_CNAME);
                if ($answer === false) {
                    exit(1);
                }

                $alias = null;
                foreach ($answer as $record) {
                    if ($record['type'] === 'A') {
                        $addresses[] = $record['ip'];
                    } elseif ($record['type'] === 'AAAA') {
                        $addresses[] = $record['ipv6'];
                    } elseif ($record['type'] === 'CNAME'
                        && strtolower(rtrim($record['host'], '.')) === $name) {
                        $target = strtolower(rtrim($record['target'], '.'));
                        if ($alias !== null && $alias !== $target) {
                            exit(1);
                        }
                        $alias = $target;
                    }
                }

                if (count($addresses) > 64) {
                    exit(1);
                }
                if ($alias === null) {
                    echo json_encode(array_values(array_unique($addresses)), JSON_THROW_ON_ERROR);
                    exit;
                }
                $name = $alias;
            }
            exit(1);
            PHP;

        $process = new Process([PHP_BINARY, '-r', $lookup, $hostname], timeout: $timeoutSeconds);

        try {
            if ($process->run() !== 0) {
                return [];
            }
            $addresses = json_decode($process->getOutput(), true, 16, JSON_THROW_ON_ERROR);
        } catch (ProcessTimedOutException) {
            return null;
        } catch (RuntimeException|JsonException) {
            return [];
        }

        if (! is_array($addresses) || ! array_is_list($addresses)) {
            return [];
        }

        $result = [];
        foreach ($addresses as $address) {
            if (! is_string($address)) {
                return [];
            }
            $result[] = $address;
        }

        return $result;
    }
}
