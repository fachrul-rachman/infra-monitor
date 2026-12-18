import { router } from '@inertiajs/react';
import { useState } from 'react';
import type { FormEvent } from 'react';
import { dayString } from '../lib/time';
import { cn } from '../lib/utils';
import { Button, controlClass } from './ui';

export type HistoryRange = { from: string | null; to: string | null };

/**
 * The date filter of a history table. It asks the server for the same page with ?from and ?to, so the
 * table, its page numbers and its empty state all follow the chosen days.
 */
export default function HistoryFilter({
    range,
    only,
}: {
    range: HistoryRange;
    /** The props the server must send again. */
    only: string[];
}) {
    const [from, setFrom] = useState(range.from ?? '');
    const [to, setTo] = useState(range.to ?? '');

    function go(nextFrom: string, nextTo: string) {
        setFrom(nextFrom);
        setTo(nextTo);
        router.get(
            window.location.pathname,
            { from: nextFrom || undefined, to: nextTo || undefined },
            { preserveScroll: true, preserveState: true, replace: true, only },
        );
    }

    function submit(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        go(from, to);
    }

    const small = 'h-9 w-auto';

    return (
        <form
            onSubmit={submit}
            className="flex flex-wrap items-end gap-x-3 gap-y-2"
        >
            <label className="grid gap-1 text-fg-3">
                From
                <input
                    type="date"
                    className={cn(controlClass, small)}
                    value={from}
                    max={to || undefined}
                    onChange={(event) => setFrom(event.target.value)}
                />
            </label>
            <label className="grid gap-1 text-fg-3">
                To
                <input
                    type="date"
                    className={cn(controlClass, small)}
                    value={to}
                    min={from || undefined}
                    onChange={(event) => setTo(event.target.value)}
                />
            </label>
            <Button type="submit">Apply</Button>
            <Button type="button" onClick={() => go(dayString(), dayString())}>
                Today
            </Button>
            <Button type="button" onClick={() => go(dayString(6), dayString())}>
                7 days
            </Button>
            {(range.from || range.to) && (
                <Button type="button" onClick={() => go('', '')}>
                    Clear
                </Button>
            )}
        </form>
    );
}
