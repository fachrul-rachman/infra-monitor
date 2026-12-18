import { Link } from '@inertiajs/react';
import { useEffect, useId, useRef, useState } from 'react';
import type { ComponentProps, ReactNode, Ref } from 'react';
import { formatRelative, formatTime } from '../lib/time';
import { cn } from '../lib/utils';
import {
    CheckIcon,
    CloseIcon,
    CopyIcon,
    CriticalIcon,
    HealthyIcon,
    UnknownIcon,
    WarningIcon,
} from './icons';

// The shared parts every screen is built from. Do not restyle status, time,
// empty states, forms or buttons inside a page.

export type Status = 'healthy' | 'warning' | 'critical' | 'unknown';

const statuses = {
    healthy: { text: 'Healthy', tone: 'text-ok', Glyph: HealthyIcon },
    warning: { text: 'Warning', tone: 'text-warn', Glyph: WarningIcon },
    critical: { text: 'Critical', tone: 'text-crit', Glyph: CriticalIcon },
    unknown: { text: 'Unknown', tone: 'text-fg-2', Glyph: UnknownIcon },
} satisfies Record<Status, { text: string; tone: string; Glyph: unknown }>;

/** The one status mark: its own glyph, a color and a word. */
export function StatusBadge({
    status,
    label,
}: {
    status: Status;
    label?: string;
}) {
    const { text, tone, Glyph } = statuses[status];

    return (
        <span
            className={cn(
                'inline-flex items-center gap-2 text-sm font-medium',
                tone,
            )}
        >
            <Glyph className="size-4 shrink-0" />
            {label ?? text}
        </span>
    );
}

/** A figure and what it counts. Numbers only: no sparkline, no icon filler. */
export function Stat({
    status,
    value,
    hint,
}: {
    status: Status;
    value: number;
    hint?: string;
}) {
    return (
        <div className="grid content-start gap-2">
            <dt>
                <StatusBadge status={status} />
            </dt>
            <dd className="font-mono text-4xl leading-10 tabular-nums">
                {value}
            </dd>
            {hint && <dd className="text-fg-3">{hint}</dd>}
        </div>
    );
}

export function Panel({
    title,
    headingRef,
    actions,
    flush = false,
    className,
    children,
}: {
    title?: string;
    /** Lets a page move focus to the heading, for example when editing starts. */
    headingRef?: Ref<HTMLHeadingElement>;
    actions?: ReactNode;
    flush?: boolean;
    className?: string;
    children: ReactNode;
}) {
    const headingId = useId();

    return (
        <section
            aria-labelledby={title ? headingId : undefined}
            className={cn('min-w-0 rounded-xl border bg-card', className)}
        >
            {title && (
                <header className="flex flex-wrap items-center justify-between gap-4 border-b px-5 py-4">
                    <h2
                        ref={headingRef}
                        id={headingId}
                        tabIndex={headingRef ? -1 : undefined}
                        className="text-base font-medium focus:outline-none"
                    >
                        {title}
                    </h2>
                    {actions}
                </header>
            )}
            <div className={flush ? undefined : 'p-5'}>{children}</div>
        </section>
    );
}

export function PageHeader({
    title,
    status,
    meta,
    actions,
    back,
}: {
    title: string;
    status?: ReactNode;
    meta?: ReactNode;
    actions?: ReactNode;
    back?: { href: string; label: string };
}) {
    return (
        <header className="mb-6 flex flex-wrap items-start justify-between gap-4">
            <div className="min-w-0">
                {back && (
                    <Link
                        href={back.href}
                        className="mb-2 inline-block text-fg-2 transition-colors duration-150 ease-soft hover:text-fg"
                    >
                        {back.label}
                    </Link>
                )}
                <div className="flex flex-wrap items-center gap-x-4 gap-y-2">
                    <h1 className="text-3xl leading-9 font-medium break-words">
                        {title}
                    </h1>
                    {status}
                </div>
                {meta && <p className="mt-2 break-words text-fg-2">{meta}</p>}
            </div>
            {actions && <div className="flex flex-wrap gap-2">{actions}</div>}
        </header>
    );
}

type ButtonVariant = 'primary' | 'secondary' | 'ghost' | 'danger';

const variants: Record<ButtonVariant, string> = {
    primary: 'bg-accent text-on-accent hover:bg-accent/90',
    secondary: 'border bg-raised text-fg hover:bg-raised/60',
    ghost: 'text-fg-2 hover:bg-raised hover:text-fg',
    danger: 'border bg-raised text-crit hover:bg-raised/60',
};

/** Also used for links that look like buttons. */
export function buttonClass(
    variant: ButtonVariant = 'secondary',
    className?: string,
) {
    return cn(
        'inline-flex h-11 items-center justify-center gap-2 rounded-lg px-4 text-sm font-medium whitespace-nowrap transition-colors duration-150 ease-soft disabled:pointer-events-none disabled:opacity-50 md:h-9',
        variants[variant],
        className,
    );
}

/** Inside a form it submits unless it has type="button". */
export function Button({
    variant,
    className,
    ...props
}: ComponentProps<'button'> & { variant?: ButtonVariant }) {
    return <button className={buttonClass(variant, className)} {...props} />;
}

export type Pages = {
    prev_page_url: string | null;
    next_page_url: string | null;
    current_page?: number;
    last_page?: number;
};

/** Says that a history table is limited to recent days, so a short list is not a mystery. */
export function HistoryWindow({ days }: { days: number }) {
    return <span className="text-fg-3">Last {days} days</span>;
}

export type Paginated<T> = Pages & { data: T[] };

/** Previous and next links for a Laravel paginator. Nothing for a single page. */
export function Pagination({
    page,
    label,
    previous = 'Previous',
    next = 'Next',
    className,
}: {
    page: Pages;
    label: string;
    previous?: string;
    next?: string;
    className?: string;
}) {
    if (!page.prev_page_url && !page.next_page_url) {
        return null;
    }

    return (
        <nav
            aria-label={label}
            className={cn('mt-4 flex flex-wrap gap-2', className)}
        >
            {page.prev_page_url && (
                <Link
                    href={page.prev_page_url}
                    className={buttonClass('secondary')}
                >
                    {previous}
                </Link>
            )}
            {page.current_page !== undefined &&
                page.last_page !== undefined && (
                    <span className="self-center px-2 text-fg-3 tabular-nums">
                        Page {page.current_page} of {page.last_page}
                    </span>
                )}
            {page.next_page_url && (
                <Link
                    href={page.next_page_url}
                    className={buttonClass('secondary')}
                >
                    {next}
                </Link>
            )}
        </nav>
    );
}

export const controlClass =
    'h-11 w-full rounded-lg border bg-page px-3 text-base text-fg placeholder:text-fg-3 aria-[invalid=true]:border-crit md:h-9 md:text-sm';

/** A visible label, the control and its error next to it. */
export function Field({
    label,
    error,
    children,
}: {
    label: string;
    error?: string;
    children: ReactNode;
}) {
    return (
        <label className="grid gap-2 font-medium">
            {label}
            {children}
            {error && (
                <span role="alert" className="font-normal text-crit">
                    {error}
                </span>
            )}
        </label>
    );
}

const notices = {
    info: 'bg-raised text-fg',
    success: 'border-ok/30 bg-ok/10 text-ok',
    warning: 'border-warn/30 bg-warn/10 text-warn',
} as const;

export function Notice({
    tone = 'info',
    children,
}: {
    tone?: keyof typeof notices;
    children: ReactNode;
}) {
    return (
        <p
            role={tone === 'warning' ? 'alert' : 'status'}
            className={cn('mb-4 rounded-lg border px-4 py-3', notices[tone])}
        >
            {children}
        </p>
    );
}

/** What is missing, and what to do next. */
export function EmptyState({
    title,
    action,
    children,
}: {
    title: string;
    action?: ReactNode;
    children?: ReactNode;
}) {
    return (
        <div className="px-5 py-10 text-center">
            <p className="font-medium">{title}</p>
            {children && <p className="mt-1 text-fg-2">{children}</p>}
            {action && <div className="mt-4">{action}</div>}
        </div>
    );
}

export type Column<T> = {
    header: string;
    cell: (row: T) => ReactNode;
    className?: string;
    /** Shown first and without a caption when the table becomes stacked rows. */
    primary?: boolean;
};

/**
 * A table when its own container is at least 42rem wide, stacked rows below.
 * It follows the container, not the screen, so an open sidebar cannot squeeze it.
 * Place it in a flush Panel.
 */
export function DataTable<T>({
    caption,
    columns,
    rows,
    rowKey,
}: {
    caption: string;
    columns: Column<T>[];
    rows: T[];
    rowKey: (row: T) => string | number;
}) {
    return (
        <div className="@container">
            <div className="hidden overflow-x-auto @2xl:block">
                <table className="w-full text-left">
                    <caption className="sr-only">{caption}</caption>
                    <thead>
                        <tr>
                            {columns.map((column) => (
                                <th
                                    key={column.header}
                                    scope="col"
                                    className="h-10 px-5 text-xs font-normal text-fg-3"
                                >
                                    {column.header}
                                </th>
                            ))}
                        </tr>
                    </thead>
                    <tbody>
                        {rows.map((row) => (
                            <tr key={rowKey(row)} className="border-t">
                                {columns.map((column) => (
                                    <td
                                        key={column.header}
                                        className={cn(
                                            'px-5 py-3 align-middle',
                                            column.className,
                                        )}
                                    >
                                        {column.cell(row)}
                                    </td>
                                ))}
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
            <ul className="divide-y @2xl:hidden">
                {rows.map((row) => (
                    <li key={rowKey(row)} className="grid gap-2 p-4">
                        {columns.map((column) =>
                            column.primary ? (
                                <div key={column.header} className="min-w-0">
                                    {column.cell(row)}
                                </div>
                            ) : (
                                <div
                                    key={column.header}
                                    className="flex items-start justify-between gap-4"
                                >
                                    <span className="text-fg-3">
                                        {column.header}
                                    </span>
                                    <span
                                        className={cn(
                                            'min-w-0 text-right break-words',
                                            column.className,
                                        )}
                                    >
                                        {column.cell(row)}
                                    </span>
                                </div>
                            ),
                        )}
                    </li>
                ))}
            </ul>
        </div>
    );
}

/** An icon-only button. The label is its accessible name and its tooltip. */
export function IconButton({
    label,
    variant = 'ghost',
    className,
    children,
    ...props
}: ComponentProps<'button'> & { label: string; variant?: ButtonVariant }) {
    return (
        <button
            type="button"
            aria-label={label}
            title={label}
            className={cn(
                'inline-flex size-11 shrink-0 items-center justify-center rounded-lg transition-colors duration-150 ease-soft disabled:pointer-events-none disabled:opacity-50 md:size-9',
                variants[variant],
                className,
            )}
            {...props}
        >
            {children}
        </button>
    );
}

/**
 * A native modal dialog. The browser handles focus, Escape and the inert page.
 * The content mounts only while open, so a form starts fresh each time.
 */
export function Modal({
    open,
    onClose,
    title,
    children,
}: {
    open: boolean;
    onClose: () => void;
    title: string;
    children: ReactNode;
}) {
    const dialog = useRef<HTMLDialogElement>(null);
    const titleId = useId();

    useEffect(() => {
        const element = dialog.current;
        if (element === null) {
            return;
        }
        if (open && !element.open) {
            element.showModal();
            element
                .querySelector<HTMLElement>('input, select, textarea')
                ?.focus();
        } else if (!open && element.open) {
            element.close();
        }
    }, [open]);

    return (
        <dialog
            ref={dialog}
            aria-labelledby={titleId}
            closedby="any"
            onClose={onClose}
            onClick={(event) => {
                // Only the backdrop reaches the dialog itself: the panel fills it.
                if (event.target === event.currentTarget) {
                    onClose();
                }
            }}
            className="m-auto w-[calc(100%-2rem)] max-w-lg rounded-xl border bg-card p-0 text-fg backdrop:bg-scrim/60"
        >
            <div className="flex max-h-[calc(100dvh-2rem)] flex-col">
                <header className="flex items-center justify-between gap-4 border-b py-3 pr-3 pl-5">
                    <h1 id={titleId} className="text-base font-medium">
                        {title}
                    </h1>
                    <IconButton label="Close" onClick={onClose}>
                        <CloseIcon className="size-[18px]" />
                    </IconButton>
                </header>
                <div className="overflow-y-auto p-5">{open && children}</div>
            </div>
        </dialog>
    );
}

// A page served over plain HTTP has no async clipboard, so fall back once.
function legacyCopy(text: string): boolean {
    const field = document.createElement('textarea');
    field.value = text;
    field.setAttribute('readonly', '');
    field.style.cssText = 'position:fixed;top:0;opacity:0';
    document.body.append(field);
    field.select();
    try {
        return document.execCommand('copy');
    } finally {
        field.remove();
    }
}

/** A command or snippet with a copy button that says whether it worked. */
export function CodeBlock({
    label,
    children,
}: {
    label: string;
    children: string;
}) {
    const [state, setState] = useState<'idle' | 'copied' | 'failed'>('idle');
    const timer = useRef<number>(undefined);

    useEffect(() => () => window.clearTimeout(timer.current), []);

    async function copy() {
        let copied = false;
        try {
            await navigator.clipboard.writeText(children);
            copied = true;
        } catch {
            copied = legacyCopy(children);
        }
        window.clearTimeout(timer.current);
        setState(copied ? 'copied' : 'failed');
        timer.current = window.setTimeout(() => setState('idle'), 2000);
    }

    return (
        <div className="relative rounded-lg border bg-page">
            <pre className="overflow-x-auto p-4 pr-28 font-mono text-xs leading-5">
                <code>{children}</code>
            </pre>
            <div className="absolute top-1 right-1 flex items-center gap-1">
                <span role="status" className="text-xs text-fg-2">
                    {state === 'copied' && 'Copied'}
                    {state === 'failed' && 'Copy failed'}
                </span>
                <IconButton label={'Copy ' + label} onClick={copy}>
                    {state === 'copied' ? (
                        <CheckIcon className="size-4" />
                    ) : (
                        <CopyIcon className="size-4" />
                    )}
                </IconButton>
            </div>
        </div>
    );
}

/** Relative time that keeps itself current; the full time is the tooltip. */
export function RelativeTime({
    value,
    timeZone,
    className,
}: {
    value: string;
    timeZone?: string;
    className?: string;
}) {
    const [now, setNow] = useState(() => Date.now());

    useEffect(() => {
        const timer = window.setInterval(() => setNow(Date.now()), 30_000);

        return () => window.clearInterval(timer);
    }, []);

    return (
        <time
            dateTime={value}
            title={formatTime(value, timeZone)}
            className={className}
        >
            {formatRelative(value, now)}
        </time>
    );
}
