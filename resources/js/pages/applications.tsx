import { Head, Link, useForm, usePage, usePoll } from '@inertiajs/react';
import { useId, useState } from 'react';
import type { FormEvent } from 'react';
import AdminLayout from '../components/admin-layout';
import ExternalCheckStatus from '../components/external-check-status';
import type { MonitoredApplication } from '../components/external-check-status';
import { ArchiveIcon, EditIcon, PlusIcon } from '../components/icons';
import {
    Button,
    DataTable,
    EmptyState,
    Field,
    IconButton,
    Modal,
    Notice,
    PageHeader,
    Panel,
    controlClass,
} from '../components/ui';

type Application = MonitoredApplication & {
    has_external_bearer_token: boolean;
    server_id: number | null;
    server: { id: number; name: string } | null;
};
type ServerOption = { id: number; name: string };

function ApplicationForm({
    application,
    servers,
    onFinish,
}: {
    application: Application | null;
    servers: ServerOption[];
    onFinish: () => void;
}) {
    const tokenHelp = useId();
    const form = useForm({
        name: application?.name ?? '',
        environment: application?.environment ?? '',
        url: application?.url ?? '',
        expected_http_status: String(application?.expected_http_status ?? 200),
        external_check_enabled: application?.external_check_enabled ?? true,
        server_id: application?.server_id ? String(application.server_id) : '',
        external_bearer_token: '',
        clear_external_bearer_token: false,
    });
    const hasToken = application?.has_external_bearer_token ?? false;
    const addressChanged =
        application !== null && form.data.url.trim() !== application.url;

    function save(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        const options = { preserveScroll: true, onSuccess: onFinish };
        if (application) {
            form.patch('/applications/' + application.id, options);
        } else {
            form.post('/applications', options);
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
            <Field label="Address to check" error={form.errors.url}>
                <input
                    className={controlClass}
                    type="url"
                    required
                    maxLength={2048}
                    placeholder="https://app.example.com/health"
                    value={form.data.url}
                    aria-invalid={Boolean(form.errors.url)}
                    onChange={(event) => {
                        form.setData({
                            ...form.data,
                            url: event.target.value,
                            external_bearer_token: '',
                            clear_external_bearer_token: false,
                        });
                    }}
                />
            </Field>
            <div className="grid gap-2">
                <Field
                    label="Bearer token (optional)"
                    error={form.errors.external_bearer_token}
                >
                    <input
                        className={controlClass}
                        type="password"
                        autoComplete="new-password"
                        maxLength={4096}
                        disabled={form.data.clear_external_bearer_token}
                        value={form.data.external_bearer_token}
                        aria-describedby={tokenHelp}
                        aria-invalid={Boolean(
                            form.errors.external_bearer_token,
                        )}
                        onChange={(event) =>
                            form.setData(
                                'external_bearer_token',
                                event.target.value,
                            )
                        }
                    />
                </Field>
                <p id={tokenHelp} className="text-fg-3">
                    {hasToken && addressChanged
                        ? 'Changing the address clears the saved token. Enter a token for the new address if needed.'
                        : hasToken
                          ? 'Token saved. Leave blank to keep it or enter a replacement.'
                          : 'For HTTPS checks only. Enter the token without the Bearer prefix.'}
                </p>
            </div>
            {hasToken && !addressChanged && (
                <label className="flex min-h-11 items-center gap-3 font-medium md:min-h-9">
                    <input
                        type="checkbox"
                        checked={form.data.clear_external_bearer_token}
                        onChange={(event) =>
                            form.setData({
                                ...form.data,
                                clear_external_bearer_token:
                                    event.target.checked,
                                external_bearer_token: '',
                            })
                        }
                    />
                    Remove saved token
                </label>
            )}
            <div className="grid gap-4 sm:grid-cols-2">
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
                <Field label="Server" error={form.errors.server_id}>
                    <select
                        className={controlClass}
                        value={form.data.server_id}
                        aria-invalid={Boolean(form.errors.server_id)}
                        onChange={(event) =>
                            form.setData('server_id', event.target.value)
                        }
                    >
                        <option value="">No server</option>
                        {servers.map((server) => (
                            <option value={server.id} key={server.id}>
                                {server.name}
                            </option>
                        ))}
                    </select>
                </Field>
            </div>
            <Field
                label="Expected HTTP status"
                error={form.errors.expected_http_status}
            >
                <input
                    className={controlClass}
                    type="number"
                    min={200}
                    max={599}
                    required
                    value={form.data.expected_http_status}
                    aria-invalid={Boolean(form.errors.expected_http_status)}
                    onChange={(event) =>
                        form.setData('expected_http_status', event.target.value)
                    }
                />
            </Field>
            <label className="flex min-h-11 items-center gap-3 font-medium md:min-h-9">
                <input
                    type="checkbox"
                    checked={form.data.external_check_enabled}
                    onChange={(event) =>
                        form.setData(
                            'external_check_enabled',
                            event.target.checked,
                        )
                    }
                />
                Check this application from outside
            </label>
            {form.errors.external_check_enabled && (
                <p role="alert" className="text-crit">
                    {form.errors.external_check_enabled}
                </p>
            )}
            <div className="flex flex-wrap justify-end gap-2">
                <Button type="button" onClick={onFinish}>
                    Cancel
                </Button>
                <Button
                    type="submit"
                    variant="primary"
                    disabled={form.processing}
                >
                    {application ? 'Save changes' : 'Add application'}
                </Button>
            </div>
        </form>
    );
}

function ArchiveButton({ application }: { application: Application }) {
    const form = useForm({});

    function archive() {
        if (
            window.confirm(
                'Archive ' +
                    application.name +
                    '? The registration and its history will be kept.',
            )
        ) {
            form.post('/applications/' + application.id + '/archive', {
                preserveScroll: true,
            });
        }
    }

    return (
        <IconButton
            variant="danger"
            label={'Archive ' + application.name}
            disabled={form.processing}
            onClick={archive}
        >
            <ArchiveIcon className="size-4" />
        </IconButton>
    );
}

export default function Applications({
    applications,
    servers,
    liveChecksEnabled,
}: {
    applications: Application[];
    servers: ServerOption[];
    liveChecksEnabled: boolean;
}) {
    // "new" in the address opens the add dialog, so the Overview can link to it.
    const [dialog, setDialog] = useState<Application | 'new' | null>(() =>
        new URLSearchParams(window.location.search).has('new') ? 'new' : null,
    );
    const { flash } = usePage();
    usePoll(30_000, { only: ['applications'] });
    const editing =
        dialog !== null && dialog !== 'new'
            ? (applications.find(
                  (application) => application.id === dialog.id,
              ) ?? null)
            : null;
    const open = dialog === 'new' || editing !== null;
    const addButton = (
        <Button variant="primary" onClick={() => setDialog('new')}>
            <PlusIcon className="size-4" />
            Add application
        </Button>
    );

    return (
        <AdminLayout>
            <Head title="Applications" />
            <PageHeader title="Applications" actions={addButton} />
            {typeof flash?.notice === 'string' && (
                <Notice tone="success">{flash.notice}</Notice>
            )}
            {!liveChecksEnabled && (
                <Notice>
                    Live checks are off on this installation, so statuses stay
                    Unknown. Set EXTERNAL_MONITORING_ENABLED=true on the monitor
                    and restart its scheduler and worker to start checking.
                </Notice>
            )}
            <Panel flush>
                {applications.length === 0 ? (
                    <EmptyState title="No applications yet" action={addButton}>
                        Add an application to start checking it from outside.
                    </EmptyState>
                ) : (
                    <DataTable
                        caption="Registered applications"
                        rows={applications}
                        rowKey={(application) => application.id}
                        columns={[
                            {
                                header: 'Application',
                                primary: true,
                                cell: (application) => (
                                    <Link
                                        href={'/applications/' + application.id}
                                        className="font-medium break-words underline-offset-4 hover:underline"
                                    >
                                        {application.name}
                                    </Link>
                                ),
                            },
                            {
                                header: 'Environment',
                                cell: (application) => application.environment,
                            },
                            {
                                header: 'Address',
                                className:
                                    'font-mono text-xs break-all text-fg-2',
                                cell: (application) => application.url,
                            },
                            {
                                header: 'Server',
                                cell: (application) =>
                                    application.server ? (
                                        <Link
                                            href={
                                                '/servers/' +
                                                application.server.id
                                            }
                                            className="underline-offset-4 hover:underline"
                                        >
                                            {application.server.name}
                                        </Link>
                                    ) : (
                                        <span className="text-fg-3">None</span>
                                    ),
                            },
                            {
                                header: 'Status',
                                cell: (application) => (
                                    <ExternalCheckStatus
                                        monitor={application.monitor}
                                    />
                                ),
                            },
                            {
                                header: 'Actions',
                                primary: true,
                                className: 'text-right',
                                cell: (application) =>
                                    application.archived_at === null && (
                                        <div className="flex justify-end gap-1">
                                            <IconButton
                                                label={
                                                    'Edit ' + application.name
                                                }
                                                onClick={() =>
                                                    setDialog(application)
                                                }
                                            >
                                                <EditIcon className="size-4" />
                                            </IconButton>
                                            <ArchiveButton
                                                application={application}
                                            />
                                        </div>
                                    ),
                            },
                        ]}
                    />
                )}
            </Panel>
            <Modal
                open={open}
                onClose={() => setDialog(null)}
                title={editing ? 'Edit application' : 'Add application'}
            >
                <ApplicationForm
                    key={editing?.id ?? 'new'}
                    application={editing}
                    servers={servers}
                    onFinish={() => setDialog(null)}
                />
            </Modal>
        </AdminLayout>
    );
}
