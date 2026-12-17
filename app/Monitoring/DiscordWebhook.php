<?php

namespace App\Monitoring;

final class DiscordWebhook
{
    public function url(): ?string
    {
        $url = config()->string('monitoring.discord_webhook');

        return preg_match('~\Ahttps://discord\.com/api/(?:v10/)?webhooks/[0-9]{15,25}/[A-Za-z0-9_-]{20,200}\z~', $url) === 1
            ? $url : null;
    }
}
