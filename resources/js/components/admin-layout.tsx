import { Link, usePage, usePoll } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';
import type { ReactNode } from 'react';
import { cn } from '../lib/utils';
import {
    ApplicationsIcon,
    BackupsIcon,
    CloseIcon,
    CollapseIcon,
    ExpandIcon,
    IncidentsIcon,
    MenuIcon,
    OverviewIcon,
    SecurityIcon,
    ServersIcon,
    SignOutIcon,
} from './icons';

const STORAGE_KEY = 'infra-monitor.sidebar';

const sections = [
    { href: '/', label: 'Overview', Icon: OverviewIcon },
    { href: '/incidents', label: 'Incidents', Icon: IncidentsIcon },
    { href: '/applications', label: 'Applications', Icon: ApplicationsIcon },
    { href: '/servers', label: 'Servers', Icon: ServersIcon },
    { href: '/backups', label: 'Backups', Icon: BackupsIcon },
    { href: '/security', label: 'Security', Icon: SecurityIcon },
];

// A collapsed rail shows each label as a tooltip. The label stays in the DOM,
// so it is still the control's accessible name. Hovering the tooltip keeps it open.
const tooltipClass =
    'pointer-events-none absolute top-1/2 left-full z-30 -translate-y-1/2 rounded-md border bg-raised px-3 py-1 text-xs whitespace-nowrap text-fg opacity-0 transition-opacity duration-150 ease-soft group-hover:pointer-events-auto group-hover:opacity-100 group-focus-visible:pointer-events-auto group-focus-visible:opacity-100';

function itemClass(active: boolean, collapsed: boolean) {
    return cn(
        'group relative flex h-11 w-full items-center gap-3 rounded-lg text-sm font-medium transition-colors duration-150 ease-soft md:h-9',
        collapsed ? 'justify-center' : 'px-3',
        active
            ? 'bg-raised text-fg shadow-[inset_0_1px_0_rgb(255_255_255/0.08)]'
            : 'text-fg-2 hover:bg-raised/60 hover:text-fg',
    );
}

function readCollapsed(): boolean {
    try {
        return window.localStorage.getItem(STORAGE_KEY) === 'collapsed';
    } catch {
        return false;
    }
}

function Brand({ collapsed }: { collapsed: boolean }) {
    return collapsed ? (
        <span className="mx-auto font-mono text-base font-medium">IM</span>
    ) : (
        <span className="text-base font-medium">Infra Monitor</span>
    );
}

function NavList({
    collapsed,
    onNavigate,
}: {
    collapsed: boolean;
    onNavigate?: () => void;
}) {
    const { url, props } = usePage();

    return (
        <ul className="grid gap-1">
            {sections.map(({ href, label, Icon }) => {
                const active =
                    href === '/' ? url === '/' : url.startsWith(href);
                const count = href === '/incidents' ? props.incidentCount : 0;

                return (
                    <li key={href}>
                        <Link
                            href={href}
                            onClick={onNavigate}
                            aria-current={active ? 'page' : undefined}
                            className={itemClass(active, collapsed)}
                        >
                            <Icon className="size-[18px] shrink-0" />
                            <span
                                className={
                                    collapsed ? tooltipClass : 'truncate'
                                }
                            >
                                {label}
                            </span>
                            {count > 0 && (
                                <span
                                    className={
                                        collapsed
                                            ? 'absolute top-1 right-1 size-2 rounded-full bg-crit'
                                            : 'ml-auto rounded-md bg-crit/15 px-2 font-mono text-xs text-crit'
                                    }
                                >
                                    {!collapsed && count}
                                    <span className="sr-only">
                                        {collapsed ? count : ''} active
                                    </span>
                                </span>
                            )}
                        </Link>
                    </li>
                );
            })}
        </ul>
    );
}

function SignOut({ collapsed }: { collapsed: boolean }) {
    return (
        <Link
            href="/logout"
            method="post"
            as="button"
            className={itemClass(false, collapsed)}
        >
            <SignOutIcon className="size-[18px] shrink-0" />
            <span className={collapsed ? tooltipClass : 'truncate'}>
                Sign out
            </span>
        </Link>
    );
}

export default function AdminLayout({ children }: { children: ReactNode }) {
    const [collapsed, setCollapsed] = useState(readCollapsed);
    const [drawerOpen, setDrawerOpen] = useState(false);
    const drawer = useRef<HTMLDialogElement>(null);
    usePoll(30_000, { only: ['incidentCount'] });

    useEffect(() => {
        try {
            window.localStorage.setItem(
                STORAGE_KEY,
                collapsed ? 'collapsed' : 'expanded',
            );
        } catch {
            // Storage can be blocked. The sidebar still works for this visit.
        }
    }, [collapsed]);

    // "[" collapses or expands the sidebar, except while typing.
    useEffect(() => {
        function onKeyDown(event: KeyboardEvent) {
            const target = event.target;
            const typing =
                target instanceof HTMLElement &&
                (target.isContentEditable ||
                    ['INPUT', 'SELECT', 'TEXTAREA'].includes(target.tagName));

            if (
                event.key === '[' &&
                !typing &&
                !event.ctrlKey &&
                !event.metaKey &&
                !event.altKey
            ) {
                setCollapsed((value) => !value);
            }
        }

        document.addEventListener('keydown', onKeyDown);

        return () => document.removeEventListener('keydown', onKeyDown);
    }, []);

    // The drawer only exists below 768px. Close it if the window grows.
    useEffect(() => {
        const wide = window.matchMedia('(min-width: 768px)');
        const close = () => {
            if (wide.matches) {
                drawer.current?.close();
            }
        };

        wide.addEventListener('change', close);

        return () => wide.removeEventListener('change', close);
    }, []);

    return (
        <div className="min-h-dvh md:flex">
            <a
                href="#content"
                className="sr-only focus:not-sr-only focus:fixed focus:top-3 focus:left-3 focus:z-50 focus:rounded-lg focus:bg-accent focus:px-4 focus:py-2 focus:text-on-accent"
            >
                Skip to content
            </a>

            <aside
                className={cn(
                    'sticky top-0 z-20 hidden h-dvh shrink-0 flex-col border-r bg-sidebar md:flex',
                    collapsed ? 'w-16' : 'w-60',
                )}
                onKeyDown={(event) => {
                    if (
                        event.key === 'Escape' &&
                        document.activeElement instanceof HTMLElement
                    ) {
                        document.activeElement.blur();
                    }
                }}
            >
                <div className="flex h-14 items-center px-4">
                    <Brand collapsed={collapsed} />
                </div>
                <nav aria-label="Main" className="flex-1 px-3 py-2">
                    <NavList collapsed={collapsed} />
                </nav>
                <div className="grid gap-1 border-t p-3">
                    <button
                        type="button"
                        aria-expanded={!collapsed}
                        aria-keyshortcuts="["
                        className={itemClass(false, collapsed)}
                        onClick={() => setCollapsed(!collapsed)}
                    >
                        {collapsed ? (
                            <ExpandIcon className="size-[18px] shrink-0" />
                        ) : (
                            <CollapseIcon className="size-[18px] shrink-0" />
                        )}
                        <span className={collapsed ? tooltipClass : 'truncate'}>
                            {collapsed ? 'Expand sidebar' : 'Collapse sidebar'}
                        </span>
                    </button>
                    <SignOut collapsed={collapsed} />
                </div>
            </aside>

            <div className="flex min-w-0 flex-1 flex-col">
                <header className="sticky top-0 z-10 flex h-14 items-center gap-3 border-b bg-sidebar px-4 md:hidden">
                    <button
                        type="button"
                        aria-label="Open menu"
                        aria-expanded={drawerOpen}
                        aria-controls="nav-drawer"
                        className="-ml-3 inline-flex size-11 items-center justify-center rounded-lg text-fg-2 hover:text-fg"
                        onClick={() => {
                            drawer.current?.showModal();
                            setDrawerOpen(true);
                        }}
                    >
                        <MenuIcon className="size-5" />
                    </button>
                    <Brand collapsed={false} />
                </header>
                <main
                    id="content"
                    tabIndex={-1}
                    className="min-w-0 flex-1 px-4 py-6 focus:outline-none sm:px-6 md:px-8 md:py-8"
                >
                    {children}
                </main>
            </div>

            <dialog
                ref={drawer}
                id="nav-drawer"
                aria-label="Navigation"
                className="m-0 h-dvh max-h-none w-72 max-w-[85vw] border-0 bg-transparent p-0 text-fg backdrop:bg-scrim/60"
                onClose={() => setDrawerOpen(false)}
                onClick={(event) => {
                    if (event.target === event.currentTarget) {
                        event.currentTarget.close();
                    }
                }}
            >
                <div className="flex h-full flex-col border-r bg-sidebar">
                    <div className="flex h-14 items-center justify-between pr-1 pl-4">
                        <Brand collapsed={false} />
                        <button
                            type="button"
                            aria-label="Close menu"
                            className="inline-flex size-11 items-center justify-center rounded-lg text-fg-2 hover:text-fg"
                            onClick={() => drawer.current?.close()}
                        >
                            <CloseIcon className="size-5" />
                        </button>
                    </div>
                    <nav
                        aria-label="Main"
                        className="flex-1 overflow-y-auto px-3 py-2"
                    >
                        <NavList
                            collapsed={false}
                            onNavigate={() => drawer.current?.close()}
                        />
                    </nav>
                    <div className="border-t p-3">
                        <SignOut collapsed={false} />
                    </div>
                </div>
            </dialog>
        </div>
    );
}
