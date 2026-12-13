import { useState, type ReactNode } from 'react';

/** Renders a long list one page at a time, so the page never holds thousands of nodes. */
export function Paged<T>({ items, size, children }: { items: T[]; size: number; children: (shown: T[]) => ReactNode }) {
  const [limit, setLimit] = useState(size);
  const rest = items.length - limit;

  return (
    <>
      {children(items.slice(0, limit))}
      {rest > 0 && (
        <button type="button" className="more" onClick={() => setLimit(limit + size)}>
          Show {Math.min(size, rest)} more ({rest} not shown)
        </button>
      )}
    </>
  );
}

/** A titled group whose content exists only while it is open. */
export function Group({ title, open, children }: { title: string; open?: boolean; children: ReactNode }) {
  const [expanded, setExpanded] = useState(open ?? false);

  return (
    <div className="group">
      <h3>
        <button type="button" aria-expanded={expanded} onClick={() => setExpanded(!expanded)}>
          <span aria-hidden="true">{expanded ? '\u25BE' : '\u25B8'}</span> {title}
        </button>
      </h3>
      {expanded && children}
    </div>
  );
}

/** Lets a wide table scroll sideways on a narrow screen instead of breaking its numbers. */
export function TableScroll({ children }: { children: ReactNode }) {
  return (
    <div className="scroll" tabIndex={0}>
      {children}
    </div>
  );
}
