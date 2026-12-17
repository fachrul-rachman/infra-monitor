import { Head, Link, router, useForm, usePoll } from '@inertiajs/react';
import { useState } from 'react';
import type { FormEvent } from 'react';
import AdminLayout from '../components/admin-layout';
import BackupStatus from '../components/backup-status';
import type { BackupSummary } from '../components/backup-status';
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
    controlClass,
} from '../components/ui';
import type { Paginated } from '../components/ui';

function BackupForm({
    backup,
    timezones,
    onFinish,
}: {
    backup: BackupSummary | null;
    timezones: string[];
    onFinish: () => void;
}) {
    const form = useForm({
        name: backup?.name ?? '',
        environment: backup?.environment ?? '',
        daily_time: backup?.daily_time ?? '',
        timezone: backup?.timezone ?? 'Asia/Jakarta',
    });

    function save(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        const options = { preserveScroll: true, onSuccess: onFinish };
        if (backup) {
            form.patch('/backups/' + backup.id, options);
        } else {
            form.post('/backups', options);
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
            <div className="grid gap-4 sm:grid-cols-2">
                <Field label="Daily start time" error={form.errors.daily_time}>
                    <input
                        type="time"
                        className={controlClass}
                        required
                        value={form.data.daily_time}
                        aria-invalid={Boolean(form.errors.daily_time)}
                        onChange={(event) =>
                            form.setData('daily_time', event.target.value)
                        }
                    />
                </Field>
                <Field label="Time zone" error={form.errors.timezone}>
                    <select
                        className={controlClass}
                        required
                        value={form.data.timezone}
                        aria-invalid={Boolean(form.errors.timezone)}
                        onChange={(event) =>
                            form.setData('timezone', event.target.value)
                        }
                    >
                        {timezones.map((zone) => (
                            <option key={zone}>{zone}</option>
                        ))}
                    </select>
                </Field>
            </div>
            <div className="flex flex-wrap justify-end gap-2">
                <Button type="button" onClick={onFinish}>
                    Cancel
                </Button>
                <Button
                    type="submit"
                    variant="primary"
                    disabled={form.processing}
                >
                    {backup ? 'Save changes' : 'Add backup'}
                </Button>
            </div>
        </form>
    );
}

export default function Backups({
    backups,
    timezones,
}: {
    backups: Paginated<BackupSummary>;
    timezones: string[];
}) {
    // "new" in the address opens the add dialog, so the Overview can link to it.
    const [dialog, setDialog] = useState<BackupSummary | 'new' | null>(() =>
        new URLSearchParams(window.location.search).has('new') ? 'new' : null,
    );
    usePoll(60_000, { only: ['backups'] });
    const editing =
        dialog !== null && dialog !== 'new'
            ? (backups.data.find((backup) => backup.id === dialog.id) ?? null)
            : null;
    const addButton = (
        <Button variant="primary" onClick={() => setDialog('new')}>
            <PlusIcon className="size-4" />
            Add backup
        </Button>
    );

    function archive(backup: BackupSummary) {
        if (
            window.confirm(
                'Archive this backup schedule and revoke its report token?',
            )
        ) {
            router.post(
                '/backups/' + backup.id + '/archive',
                {},
                {
                    preserveScroll: true,
                },
            );
        }
    }

    return (
        <AdminLayout>
            <Head title="Backups" />
            <PageHeader title="Backups" actions={addButton} />
            <Panel flush>
                {backups.data.length === 0 ? (
                    <EmptyState title="No backups yet" action={addButton}>
                        Add the schedule of an existing backup script to watch
                        it.
                    </EmptyState>
                ) : (
                    <DataTable
                        caption="Backup schedules"
                        rows={backups.data}
                        rowKey={(backup) => backup.id}
                        columns={[
                            {
                                header: 'Backup',
                                primary: true,
                                cell: (backup) => (
                                    <Link
                                        href={'/backups/' + backup.id}
                                        className="font-medium break-words underline-offset-4 hover:underline"
                                    >
                                        {backup.name}
                                    </Link>
                                ),
                            },
                            {
                                header: 'Environment',
                                cell: (backup) => backup.environment,
                            },
                            {
                                header: 'Schedule',
                                className: 'tabular-nums',
                                cell: (backup) =>
                                    'Daily at ' +
                                    backup.daily_time +
                                    ' ' +
                                    backup.timezone,
                            },
                            {
                                header: 'Status',
                                cell: (backup) => (
                                    <BackupStatus
                                        status={backup.status}
                                        health={backup.health}
                                    />
                                ),
                            },
                            {
                                header: 'Actions',
                                primary: true,
                                className: 'text-right',
                                cell: (backup) =>
                                    !backup.archived && (
                                        <div className="flex justify-end gap-1">
                                            <IconButton
                                                label={'Edit ' + backup.name}
                                                onClick={() =>
                                                    setDialog(backup)
                                                }
                                            >
                                                <EditIcon className="size-4" />
                                            </IconButton>
                                            <IconButton
                                                variant="danger"
                                                label={'Archive ' + backup.name}
                                                onClick={() => archive(backup)}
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
            <Pagination page={backups} label="Backup schedules pages" />
            <Modal
                open={dialog === 'new' || editing !== null}
                onClose={() => setDialog(null)}
                title={editing ? 'Edit backup schedule' : 'Add backup schedule'}
            >
                <BackupForm
                    key={editing?.id ?? 'new'}
                    backup={editing}
                    timezones={timezones}
                    onFinish={() => setDialog(null)}
                />
            </Modal>
        </AdminLayout>
    );
}
