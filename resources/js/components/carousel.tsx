import { Children, useEffect, useRef, useState } from 'react';
import type { ReactNode } from 'react';
import { cn } from '../lib/utils';
import { ChevronIcon } from './icons';

const slideWidth =
    'w-[85%] shrink-0 snap-start sm:w-[calc((100%-1rem)/2)] xl:w-[calc((100%-2rem)/3)] 2xl:w-[calc((100%-3rem)/4)]';

const arrow =
    'pointer-events-auto grid size-9 place-items-center rounded-full border bg-raised text-fg shadow-none transition-colors duration-150 ease-soft hover:bg-card disabled:opacity-0';

type View = { atStart: boolean; atEnd: boolean; first: number; last: number };

/**
 * A row of cards that scrolls sideways and snaps to a card. It uses the browser's own scrolling, so touch,
 * wheel and keyboard work without the script; the script only adds the previous and next buttons (shown
 * when the cards do not all fit) and a spoken note of which cards are in view. The ends do not wrap, so
 * the cards stay in the order the page gives them.
 */
export default function Carousel({
    label,
    noun,
    children,
}: {
    label: string;
    /** What the cards are, in the plural, for the spoken note. */
    noun: string;
    children: ReactNode;
}) {
    const track = useRef<HTMLDivElement>(null);
    const previous = useRef<HTMLButtonElement>(null);
    const next = useRef<HTMLButtonElement>(null);
    const spoken = useRef<string | null>(null);
    const [view, setView] = useState<View>({
        atStart: true,
        atEnd: true,
        first: 0,
        last: 0,
    });
    const [status, setStatus] = useState('');
    const slides = Children.toArray(children);

    useEffect(() => {
        const element = track.current;
        if (element === null) {
            return;
        }

        function measure(): View {
            const box = element!.getBoundingClientRect();
            let first = -1;
            let last = -1;
            Array.from(element!.children).forEach((child, index) => {
                const rect = child.getBoundingClientRect();
                if (rect.left >= box.left - 1 && rect.right <= box.right + 1) {
                    first = first < 0 ? index : first;
                    last = index;
                }
            });

            return {
                atStart: element!.scrollLeft <= 1,
                atEnd:
                    element!.scrollLeft + element!.clientWidth >=
                    element!.scrollWidth - 1,
                first: Math.max(first, 0),
                last: Math.max(last, 0),
            };
        }

        let frame = 0;
        let settle = 0;
        function update() {
            cancelAnimationFrame(frame);
            frame = requestAnimationFrame(() => setView(measure()));
        }
        function settled() {
            const now = measure();
            const text = `Showing ${noun} ${now.first + 1} to ${now.last + 1} of ${element!.children.length}`;
            // Stay silent on load; speak only when the cards in view change afterwards.
            if (spoken.current !== null && spoken.current !== text) {
                setStatus(text);
            }
            spoken.current = text;
        }
        function onScroll() {
            update();
            window.clearTimeout(settle);
            settle = window.setTimeout(settled, 150);
        }

        update();
        settled();
        element.addEventListener('scroll', onScroll, { passive: true });
        const observer = new ResizeObserver(() => {
            update();
            settled();
        });
        observer.observe(element);

        return () => {
            cancelAnimationFrame(frame);
            window.clearTimeout(settle);
            element.removeEventListener('scroll', onScroll);
            observer.disconnect();
        };
    }, [noun, slides.length]);

    // A button that disables itself while focused would drop focus, so hand it to the other one.
    useEffect(() => {
        if (document.activeElement === previous.current && view.atStart) {
            next.current?.focus();
        }
        if (document.activeElement === next.current && view.atEnd) {
            previous.current?.focus();
        }
    }, [view.atStart, view.atEnd]);

    function go(direction: 1 | -1) {
        const element = track.current;
        if (element === null) {
            return;
        }
        const cards = Array.from(element.children) as HTMLElement[];
        const page = Math.max(1, view.last - view.first + 1);
        const target = Math.min(
            Math.max(direction === 1 ? view.last + 1 : view.first - page, 0),
            cards.length - 1,
        );
        const left =
            cards[target].getBoundingClientRect().left -
            element.getBoundingClientRect().left +
            element.scrollLeft;
        element.scrollTo({ left });
    }

    const overflow = !(view.atStart && view.atEnd);

    return (
        <section
            aria-roledescription="carousel"
            aria-label={label}
            className="relative"
        >
            <div
                ref={track}
                role="group"
                aria-label={label + ' cards'}
                tabIndex={0}
                className="flex touch-manipulation snap-x snap-mandatory [scrollbar-width:none] gap-4 overflow-x-auto overscroll-x-contain rounded-xl motion-safe:scroll-smooth [&::-webkit-scrollbar]:hidden"
            >
                {slides.map((slide, index) => (
                    <div
                        key={index}
                        role="group"
                        aria-roledescription="slide"
                        aria-label={`${index + 1} of ${slides.length}`}
                        className={slideWidth}
                    >
                        {slide}
                    </div>
                ))}
            </div>
            {overflow && (
                <div className="pointer-events-none absolute inset-y-0 -right-4 -left-4 z-10 flex items-center justify-between">
                    <button
                        ref={previous}
                        type="button"
                        aria-label={'Previous ' + noun}
                        disabled={view.atStart}
                        onClick={() => go(-1)}
                        className={cn(arrow, 'touch-manipulation')}
                    >
                        <ChevronIcon className="size-5 -scale-x-100" />
                    </button>
                    <button
                        ref={next}
                        type="button"
                        aria-label={'Next ' + noun}
                        disabled={view.atEnd}
                        onClick={() => go(1)}
                        className={cn(arrow, 'touch-manipulation')}
                    >
                        <ChevronIcon className="size-5" />
                    </button>
                </div>
            )}
            <p className="sr-only" role="status" aria-live="polite">
                {status}
            </p>
        </section>
    );
}
