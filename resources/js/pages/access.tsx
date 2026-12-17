import { Head, Link, useForm, usePage } from '@inertiajs/react';
import { useState } from 'react';
import type { FormEvent } from 'react';
import {
    Button,
    CodeBlock,
    Field,
    buttonClass,
    controlClass,
} from '../components/ui';

type AccessProps = {
    mode: 'login' | 'challenge' | 'enroll' | 'recovery-codes';
};

const textLink =
    'justify-self-start text-fg-2 underline underline-offset-4 hover:text-fg';

function RecoveryCodes({ codes }: { codes: string[] }) {
    const [saved, setSaved] = useState(false);

    return (
        <div className="grid gap-4">
            <p>
                Store these codes somewhere private. Each code can be used once,
                and this page displays them only once.
            </p>
            <CodeBlock label="recovery codes">{codes.join('\n')}</CodeBlock>
            <label className="flex min-h-11 items-center gap-3 font-medium md:min-h-9">
                <input
                    type="checkbox"
                    checked={saved}
                    onChange={(event) => setSaved(event.target.checked)}
                />
                I saved these codes
            </label>
            {saved ? (
                <Link href="/" className={buttonClass('primary')}>
                    Continue to overview
                </Link>
            ) : (
                <Button variant="primary" disabled>
                    Continue to overview
                </Button>
            )}
        </div>
    );
}

export default function Access({ mode }: AccessProps) {
    const { flash } = usePage();
    const setupKey =
        typeof flash?.setupKey === 'string' ? flash.setupKey : null;
    const recoveryCodes = Array.isArray(flash?.recoveryCodes)
        ? flash.recoveryCodes.filter(
              (code): code is string => typeof code === 'string',
          )
        : [];
    const [recovery, setRecovery] = useState(false);
    const login = useForm({ phone: '', password: '' });
    const challenge = useForm({
        code: '',
        method: 'totp' as 'totp' | 'recovery',
    });
    const title = {
        login: 'Sign in',
        challenge: 'Verify your identity',
        enroll: 'Set up two-factor authentication',
        'recovery-codes': 'Save your recovery codes',
    }[mode];

    function sendPassword(event: FormEvent) {
        event.preventDefault();
        login.post('/login', { onFinish: () => login.reset('password') });
    }

    function sendCode(event: FormEvent) {
        event.preventDefault();
        challenge.post('/two-factor', {
            onFinish: () => challenge.reset('code'),
        });
    }

    return (
        <main className="min-h-dvh bg-page px-4 py-12 text-fg sm:grid sm:place-items-center">
            <Head title={title} />
            <section className="w-full max-w-md rounded-xl border bg-card p-6 sm:p-8">
                <p className="mb-4 font-medium text-fg-2">Infra Monitor</p>
                <h1 className="mb-6 text-2xl font-medium">{title}</h1>

                {mode === 'login' && (
                    <form onSubmit={sendPassword} className="grid gap-4">
                        <Field label="Phone number">
                            <input
                                className={controlClass}
                                type="tel"
                                autoComplete="username"
                                maxLength={32}
                                required
                                value={login.data.phone}
                                onChange={(event) =>
                                    login.setData('phone', event.target.value)
                                }
                            />
                        </Field>
                        <Field label="Password">
                            <input
                                className={controlClass}
                                type="password"
                                autoComplete="current-password"
                                maxLength={72}
                                required
                                value={login.data.password}
                                onChange={(event) =>
                                    login.setData(
                                        'password',
                                        event.target.value,
                                    )
                                }
                            />
                        </Field>
                        {(login.errors.phone || login.errors.password) && (
                            <p role="alert" className="text-crit">
                                {login.errors.phone || login.errors.password}
                            </p>
                        )}
                        <Button
                            type="submit"
                            variant="primary"
                            disabled={login.processing}
                        >
                            Continue
                        </Button>
                    </form>
                )}

                {(mode === 'enroll' || mode === 'challenge') && (
                    <form onSubmit={sendCode} className="grid gap-4">
                        {mode === 'enroll' && (
                            <div className="grid gap-2 rounded-lg bg-page p-3">
                                <p>
                                    Add a time-based account in your
                                    authenticator app using this setup key.
                                    Enter the six-digit code it generates.
                                </p>
                                {setupKey && (
                                    <>
                                        <CodeBlock label="setup key">
                                            {setupKey}
                                        </CodeBlock>
                                        <a
                                            href={
                                                'otpauth://totp/Infra%20Monitor?issuer=Infra%20Monitor&secret=' +
                                                encodeURIComponent(setupKey)
                                            }
                                            className="text-fg-2 underline underline-offset-4 hover:text-fg"
                                        >
                                            Open in my authenticator app
                                        </a>
                                    </>
                                )}
                            </div>
                        )}
                        <Field
                            label={
                                recovery
                                    ? 'Recovery code'
                                    : 'Authenticator code'
                            }
                        >
                            <input
                                key={recovery ? 'recovery' : 'totp'}
                                className={controlClass}
                                inputMode={recovery ? 'text' : 'numeric'}
                                autoComplete={
                                    recovery ? 'off' : 'one-time-code'
                                }
                                required
                                maxLength={recovery ? 64 : 6}
                                minLength={recovery ? 1 : 6}
                                value={challenge.data.code}
                                onChange={(event) =>
                                    challenge.setData(
                                        'code',
                                        event.target.value,
                                    )
                                }
                            />
                        </Field>
                        {challenge.errors.code && (
                            <p role="alert" className="text-crit">
                                {challenge.errors.code}
                            </p>
                        )}
                        <Button
                            type="submit"
                            variant="primary"
                            disabled={challenge.processing}
                        >
                            Verify
                        </Button>
                        {mode === 'challenge' && (
                            <button
                                type="button"
                                className={textLink}
                                onClick={() => {
                                    setRecovery(!recovery);
                                    challenge.setData({
                                        code: '',
                                        method: recovery ? 'totp' : 'recovery',
                                    });
                                    challenge.clearErrors();
                                }}
                            >
                                {recovery
                                    ? 'Use an authenticator code'
                                    : 'Use a recovery code'}
                            </button>
                        )}
                        <Link href="/login" className={textLink}>
                            Back to sign in
                        </Link>
                    </form>
                )}

                {mode === 'recovery-codes' && (
                    <RecoveryCodes codes={recoveryCodes} />
                )}
            </section>
        </main>
    );
}
