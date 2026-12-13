import { Paged } from './Paged';
import { errorView, type Failure } from './state';

export function ErrorMessage({ failure }: { failure: Failure }) {
  const { message, errors } = errorView(failure);

  return (
    <div className="notice notice-error" role="alert">
      <p>
        <strong>{message}</strong>
      </p>
      {errors.length > 0 && (
        <Paged items={errors} size={50}>
          {(shown) => (
            <ul>
              {shown.map((error, index) => (
                <li key={index}>
                  {error.line !== null && <strong>Line {error.line}: </strong>}
                  {error.message}
                </li>
              ))}
            </ul>
          )}
        </Paged>
      )}
    </div>
  );
}
