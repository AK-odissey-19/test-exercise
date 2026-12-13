import type { Failure } from './state';

export function ErrorMessage({ failure }: { failure: Failure }) {
  return (
    <div className="notice notice-error" role="alert">
      <p>
        <strong>{failure.message}</strong>
      </p>
      {failure.errors.length > 0 && (
        <ul>
          {failure.errors.map((error, index) => (
            <li key={index}>
              {error.line !== null && <strong>Line {error.line}: </strong>}
              {error.message}
            </li>
          ))}
        </ul>
      )}
    </div>
  );
}
