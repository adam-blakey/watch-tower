import { Form, Head, usePage } from '@inertiajs/react';

import EmailController from '@/actions/App/Http/Controllers/Settings/EmailController';
import { Button } from '@/components/ui/button';
import { SettingsShell } from '@/layouts/settings-shell';
import type { SharedProps } from '@/types/inertia';

type Props = {
    mail: {
        mailer: string;
        transport: string | null;
        host: string | null;
        port: number | string | null;
        from_address: string | null;
        from_name: string | null;
        delivers: boolean;
    };
    recipient: string;
};

export default function EmailSettings({ mail, recipient }: Props) {
    const { props } = usePage<
        SharedProps & { flash?: { success?: string; error?: string } }
    >();
    const flashSuccess = props.flash?.success;
    const flashError = props.flash?.error;

    const rows: [string, string][] = [
        ['Mailer', mail.mailer],
        ['Transport', mail.transport ?? '—'],
        ...(mail.host !== null
            ? ([
                  [
                      'Server',
                      mail.port !== null
                          ? `${mail.host}:${mail.port}`
                          : mail.host,
                  ],
              ] as [string, string][])
            : []),
        [
            'From',
            mail.from_address
                ? `${mail.from_name ?? ''} <${mail.from_address}>`.trim()
                : '—',
        ],
    ];

    return (
        <SettingsShell>
            <Head title="Email" />
            <div className="border-b border-border px-8 py-6">
                <h1 className="text-2xl font-semibold tracking-tight">Email</h1>
                <p className="text-sm text-muted-foreground">
                    The mailer issue notifications are sent with.
                </p>
            </div>

            <div className="mx-auto w-full max-w-3xl space-y-6 px-8 py-8">
                {flashSuccess && (
                    <div
                        role="status"
                        className="rounded-md border border-emerald-200 bg-emerald-50 px-3 py-2 text-sm text-emerald-700 dark:border-emerald-900/50 dark:bg-emerald-950/40 dark:text-emerald-300"
                    >
                        {flashSuccess}
                    </div>
                )}
                {flashError && (
                    <div
                        role="alert"
                        className="rounded-md border border-rose-200 bg-rose-50 px-3 py-2 text-sm break-words text-rose-700 dark:border-rose-900/50 dark:bg-rose-950/40 dark:text-rose-300"
                    >
                        {flashError}
                    </div>
                )}
                {!mail.delivers && (
                    <div
                        role="alert"
                        className="rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-800 dark:border-amber-900/50 dark:bg-amber-950/40 dark:text-amber-300"
                    >
                        The <code>{mail.transport}</code> mailer does not
                        deliver email: messages are only written to the log, so
                        nobody receives them. Set <code>MAIL_MAILER</code> and
                        the other <code>MAIL_*</code> settings to send real
                        email.
                    </div>
                )}

                <section className="rounded-lg border border-border bg-card">
                    <div className="border-b border-border px-5 py-3">
                        <h2 className="text-base font-semibold tracking-tight">
                            Configuration
                        </h2>
                    </div>
                    <dl className="divide-y divide-border">
                        {rows.map(([label, value]) => (
                            <div
                                key={label}
                                className="grid grid-cols-1 gap-1 px-5 py-3 text-sm sm:grid-cols-[200px_1fr]"
                            >
                                <dt className="font-medium">{label}</dt>
                                <dd className="font-mono text-muted-foreground">
                                    {value}
                                </dd>
                            </div>
                        ))}
                    </dl>
                </section>

                <section className="rounded-lg border border-border bg-card">
                    <div className="border-b border-border px-5 py-3">
                        <h2 className="text-base font-semibold tracking-tight">
                            Send a test email
                        </h2>
                    </div>
                    <Form
                        {...EmailController.send.form()}
                        className="flex flex-col gap-3 px-5 py-4 sm:flex-row sm:items-center sm:justify-between"
                    >
                        {({ processing }) => (
                            <>
                                <p className="text-sm text-muted-foreground">
                                    Sends a test email to{' '}
                                    <span className="font-medium text-foreground">
                                        {recipient}
                                    </span>{' '}
                                    straight away and shows any error from the
                                    mail server.
                                </p>
                                <Button
                                    type="submit"
                                    size="sm"
                                    disabled={processing}
                                >
                                    {processing
                                        ? 'Sending…'
                                        : 'Send test email'}
                                </Button>
                            </>
                        )}
                    </Form>
                </section>
            </div>
        </SettingsShell>
    );
}
