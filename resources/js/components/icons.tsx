import type { ReactNode, SVGProps } from 'react';

// One icon set: 24px grid, 1.5 stroke, current text color. Shapes follow the
// lucide set (ISC license). Icons are decorative; the control carries the name.
function icon(shapes: ReactNode) {
    return function Icon(props: SVGProps<SVGSVGElement>) {
        return (
            <svg
                viewBox="0 0 24 24"
                fill="none"
                stroke="currentColor"
                strokeWidth={1.5}
                strokeLinecap="round"
                strokeLinejoin="round"
                aria-hidden="true"
                {...props}
            >
                {shapes}
            </svg>
        );
    };
}

export const OverviewIcon = icon(
    <>
        <rect x="3" y="3" width="7" height="7" rx="1" />
        <rect x="14" y="3" width="7" height="7" rx="1" />
        <rect x="14" y="14" width="7" height="7" rx="1" />
        <rect x="3" y="14" width="7" height="7" rx="1" />
    </>,
);

export const IncidentsIcon = icon(
    <>
        <path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3" />
        <path d="M12 9v4" />
        <path d="M12 17h.01" />
    </>,
);

export const ApplicationsIcon = icon(
    <>
        <rect x="2" y="4" width="20" height="16" rx="2" />
        <path d="M2 8h20" />
        <path d="M6 4v4" />
        <path d="M10 4v4" />
    </>,
);

export const ServersIcon = icon(
    <>
        <rect x="2" y="2" width="20" height="8" rx="2" />
        <rect x="2" y="14" width="20" height="8" rx="2" />
        <path d="M6 6h.01" />
        <path d="M6 18h.01" />
    </>,
);

export const BackupsIcon = icon(
    <>
        <ellipse cx="12" cy="5" rx="9" ry="3" />
        <path d="M3 5v14a9 3 0 0 0 18 0V5" />
        <path d="M3 12a9 3 0 0 0 18 0" />
    </>,
);

export const SecurityIcon = icon(
    <path d="M20 13c0 5-3.5 7.5-7.66 8.95a1 1 0 0 1-.67-.01C7.5 20.5 4 18 4 13V6a1 1 0 0 1 1-1c2 0 4.5-1.2 6.24-2.72a1.17 1.17 0 0 1 1.52 0C14.51 3.81 17 5 19 5a1 1 0 0 1 1 1z" />,
);

export const PlusIcon = icon(
    <>
        <path d="M5 12h14" />
        <path d="M12 5v14" />
    </>,
);

export const EditIcon = icon(
    <>
        <path d="M21.174 6.812a1 1 0 0 0-3.986-3.987L3.842 16.174a2 2 0 0 0-.5.83l-1.321 4.352a.5.5 0 0 0 .623.622l4.353-1.32a2 2 0 0 0 .83-.497z" />
        <path d="m15 5 4 4" />
    </>,
);

export const ArchiveIcon = icon(
    <>
        <rect x="2" y="3" width="20" height="5" rx="1" />
        <path d="M4 8v11a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8" />
        <path d="M10 12h4" />
    </>,
);

export const CopyIcon = icon(
    <>
        <rect x="8" y="8" width="14" height="14" rx="2" ry="2" />
        <path d="M4 16c-1.1 0-2-.9-2-2V4c0-1.1.9-2 2-2h10c1.1 0 2 .9 2 2" />
    </>,
);

export const CheckIcon = icon(<path d="M20 6 9 17l-5-5" />);

export const MenuIcon = icon(
    <>
        <path d="M4 6h16" />
        <path d="M4 12h16" />
        <path d="M4 18h16" />
    </>,
);

export const CloseIcon = icon(
    <>
        <path d="M18 6 6 18" />
        <path d="m6 6 12 12" />
    </>,
);

export const CollapseIcon = icon(
    <>
        <rect x="3" y="3" width="18" height="18" rx="2" />
        <path d="M9 3v18" />
        <path d="m16 15-3-3 3-3" />
    </>,
);

export const ExpandIcon = icon(
    <>
        <rect x="3" y="3" width="18" height="18" rx="2" />
        <path d="M9 3v18" />
        <path d="m14 9 3 3-3 3" />
    </>,
);

export const SignOutIcon = icon(
    <>
        <path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4" />
        <path d="m16 17 5-5-5-5" />
        <path d="M21 12H9" />
    </>,
);

// Status glyphs. Each status has its own shape, so color is never the only cue.
export const HealthyIcon = icon(
    <>
        <circle cx="12" cy="12" r="9" />
        <path d="m8.5 12.5 2.5 2.5 4.5-5" />
    </>,
);

export const WarningIcon = icon(
    <>
        <path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3" />
        <path d="M12 9v4" />
        <path d="M12 17h.01" />
    </>,
);

export const CriticalIcon = icon(
    <>
        <path d="M7.86 2h8.28L22 7.86v8.28L16.14 22H7.86L2 16.14V7.86z" />
        <path d="m15 9-6 6" />
        <path d="m9 9 6 6" />
    </>,
);

export const UnknownIcon = icon(
    <>
        <path d="M10.1 2.18a9.93 9.93 0 0 1 3.8 0" />
        <path d="M17.6 3.71a9.95 9.95 0 0 1 2.69 2.7" />
        <path d="M21.82 10.1a9.93 9.93 0 0 1 0 3.8" />
        <path d="M20.29 17.6a9.95 9.95 0 0 1-2.7 2.69" />
        <path d="M13.9 21.82a9.94 9.94 0 0 1-3.8 0" />
        <path d="M6.4 20.29a9.95 9.95 0 0 1-2.69-2.7" />
        <path d="M2.18 13.9a9.93 9.93 0 0 1 0-3.8" />
        <path d="M3.71 6.4a9.95 9.95 0 0 1 2.7-2.69" />
    </>,
);

/** Points right. Rotate it for a disclosure, or mirror it for "previous". */
export const ChevronIcon = icon(<path d="m9 18 6-6-6-6" />);
