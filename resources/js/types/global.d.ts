import type { Auth } from '@/types/auth';

declare module 'react' {
    interface InputHTMLAttributes<T> {
        passwordrules?: string;
    }

    interface DialogHTMLAttributes<T> {
        closedby?: 'any' | 'closerequest' | 'none';
    }
}

declare module '@inertiajs/core' {
    export interface InertiaConfig {
        sharedPageProps: {
            name: string;
            auth: Auth;
            incidentCount: number;
            [key: string]: unknown;
        };
    }
}
