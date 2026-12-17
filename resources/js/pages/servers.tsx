import { Head, Link, router, useForm, usePoll } from '@inertiajs/react';
import { useState } from 'react';
import type { FormEvent } from 'react';
import AdminLayout from '../components/admin-layout';
import { ArchiveIcon, EditIcon, PlusIcon } from '../components/icons';
import {
    Button,
    DataTable,
    EmptyState,
    Field,
    IconButton,
    Modal,
    PageHeader,
    Pagination,
    Panel,
    StatusBadge,
    controlClass,
} from '../components/ui';
import type { Paginated, Status } from '../components/ui';
import { formatTime } from '../lib/time';

type Server = {
    id: number;
    name: string;
    environment: string;
    status: string;
    health: Status;
    last_report: string | null;
};

/** The server decides the health value; the status text stays the label. */
export function ServerStatus({
    status,
    health,
}: {
    status: string;
    health: Status;
}) {
    return <StatusBadge status={health} label={status} />;
}

function ServerForm({
    server,
    onFinish,
}: {
    server: Server | null;
    onFinish: () => void;
}) {
    const form = useForm({
        name: server?.name ?? '',
        environment: server?.environment ?? '',
    });

    function save(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        const options = { preserveScroll: true, onSuccess: onFinish };
        if (server) {
            form.patch('/servers/' + server.id, options);
        } else {
            form.post('/servers', options);
        }
    }

    return (
        <form onSubmit={save} className="grid gap-4">
            <Field label="Name" error={form.errors.name}>
                <input
                    className={controlClass}
                    required
                    maxLength={120}
                    value={form.data.name}
                    aria-invalid={Boolean(form.errors.name)}
                    onChange={(event) =>
                        form.setData('name', event.target.value)
                    }
                />
            </Field>
            <Field label="Environment" error={form.errors.environment}>
                <input
                    className={controlClass}
                    required
                    maxLength={40}
                    placeholder="e.g. Production"
                    value={form.data.environment}
                    aria-invalid={Boolean(form.errors.environment)}
                    onChange={(event) =>
                        form.setData('environment', event.target.value)
                    }
                />
            </Field>
            <div className="flex flex-wrap justify-end gap-2">
                <Button type="button" onClick={onFinish}>
                    Cancel
                </Button>
                <Button
                    type="submit"
                    variant="primary"
                    disabled={form.processing}
                >
                    {server ? 'Save changes' : 'Add server'}
                </Button>
            </div>
        </form>
    );
}

export default function Servers({ servers }: { servers: Paginated<Server> }) {
    // "new" in the address opens the add dialog, so the Overview can link to it.
    const [dialog, setDialog] = useState<Server | 'new' | null>(() =>
        new URLSearchParams(window.location.search).has('new') ? 'new' : null,
    );
    usePoll(60_000, { only: ['servers'] });
    const editing =
        dialog !== null && dialog !== 'new'
            ? (servers.data.find((server) => server.id === dialog.id) ?? null)
            : null;
    const addButton = (
        <Button variant="primary" onClick={() => setDialog('new')}>
            <PlusIcon className="size-4" />
            Add server
        </Button>
    );

    function archive(server: Server) {
        if (window.confirm('Archive this server and revoke its agent token?')) {
            router.post(
                '/servers/' + server.id + '/archive',
                {},
                {
                    preserveScroll: true,
                },
            );
        }
    }

    return (
        <AdminLayout>
            <Head title="Servers" />
            <PageHeader title="Servers" actions={addButton} />
            <Panel flush>
                {servers.data.length === 0 ? (
                    <EmptyState title="No servers yet" action={addButton}>
                        Add the server that runs your applications.
                    </EmptyState>
                ) : (
                    <DataTable
                        caption="Registered servers"
                        rows={servers.data}
                        rowKey={(server) => server.id}
                        columns={[
                            {
                                header: 'Server',
                                primary: true,
                                cell: (server) => (
                                    <Link
                                        href={'/servers/' + server.id}
                                        className="font-medium break-words underline-offset-4 hover:underline"
                                    >
                                        {server.name}
                                    </Link>
                                ),
                            },
                            {
                                header: 'Environment',
                                cell: (server) => server.environment,
                            },
                            {
                                header: 'Status',
                                cell: (server) => (
                                    <ServerStatus
                                        status={server.status}
                                        health={server.health}
                                    />
                                ),
                            },
                            {
                                header: 'Last report',
                                className: 'tabular-nums',
                                cell: (server) =>
                                    server.last_report
                                        ? formatTime(server.last_report)
                                        : '—',
                            },
                            {
                                header: 'Actions',
                                primary: true,
                                className: 'text-right',
                                cell: (server) =>
                                    server.status !== 'Archived' && (
                                        <div className="flex justify-end gap-1">
                                            <IconButton
                                                label={'Edit ' + server.name}
                                                onClick={() =>
                                                    setDialog(server)
                                                }
                                            >
                                                <EditIcon className="size-4" />
                                            </IconButton>
                                            <IconButton
                                                variant="danger"
                                                label={'Archive ' + server.name}
                                                onClick={() => archive(server)}
                                            >
                                                <ArchiveIcon className="size-4" />
                                            </IconButton>
                                        </div>
                                    ),
                            },
                        ]}
                    />
                )}
            </Panel>
            <Pagination page={servers} label="Server pages" />
            <Modal
                open={dialog === 'new' || editing !== null}
                onClose={() => setDialog(null)}
                title={editing ? 'Edit server' : 'Add server'}
            >
                <ServerForm
                    key={editing?.id ?? 'new'}
                    server={editing}
                    onFinish={() => setDialog(null)}
                />
            </Modal>
        </AdminLayout>
    );
}
