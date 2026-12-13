import { useRef, useState, type ChangeEvent, type FormEvent } from 'react';
import { METRIC_LABELS, METRICS, reconcile, type ReconcileDay, type Reconciliation } from './api';
import { ErrorMessage } from './ErrorMessage';
import { snapshot } from './files';
import { formatZar } from './money';
import { Group, Paged, TableScroll } from './Paged';
import { PAGE_DAYS, rangeError, toFailure, type Failure } from './state';

type Outcome = { dataVersion: number } & ({ result: Reconciliation } | { failure: Failure });

export function ReconcileSection({ dataVersion }: { dataVersion: number }) {
  const [file, setFile] = useState<File | null>(null);
  const [from, setFrom] = useState('');
  const [to, setTo] = useState('');
  const [busy, setBusy] = useState(false);
  const [outcome, setOutcome] = useState<Outcome | null>(null);
  const request = useRef(0);
  const selection = useRef(0);

  const invalid = rangeError(from, to);
  // A comparison made before the latest import no longer describes the dashboard.
  const current = outcome?.dataVersion === dataVersion ? outcome : null;

  function invalidate() {
    request.current += 1;
    setBusy(false);
    setOutcome(null);
  }

  async function chooseFile(event: ChangeEvent<HTMLInputElement>) {
    const input = event.currentTarget;
    const picked = input.files?.[0];
    const id = ++selection.current;
    invalidate();
    setFile(null);
    if (!picked) return;
    try {
      const copy = await snapshot(picked);
      if (selection.current === id) setFile(copy);
    } catch {
      if (selection.current === id) {
        setOutcome({ dataVersion, failure: { message: 'Could not read the file.', errors: [] } });
      }
    } finally {
      input.value = '';
    }
  }

  async function submit(event: FormEvent) {
    event.preventDefault();
    if (!file || invalid) return;
    invalidate();
    const id = request.current;
    setBusy(true);
    let next: Outcome;
    try {
      next = { dataVersion, result: await reconcile(file, from, to) };
    } catch (error) {
      next = { dataVersion, failure: toFailure(error, false) };
    }
    if (request.current !== id) return;
    setOutcome(next);
    setBusy(false);
  }

  return (
    <section aria-labelledby="reconcile-heading">
      <h2 id="reconcile-heading">3. Check against the partner portal</h2>
      <p>
        Choose the daily totals exported from the portal. Add a date range to also find days that the portal file
        leaves out.
      </p>
      <form onSubmit={(event) => void submit(event)}>
        <label className="field">
          <span>Portal CSV file</span>
          <input type="file" accept=".csv,text/csv" onChange={(event) => void chooseFile(event)} />
        </label>
        {file && (
          <p>
            Selected file: <strong>{file.name}</strong>
          </p>
        )}
        <div className="row">
          <label className="field">
            <span>From (optional)</span>
            <input
              type="date"
              value={from}
              onChange={(event) => {
                setFrom(event.currentTarget.value);
                invalidate();
              }}
            />
          </label>
          <label className="field">
            <span>To (optional)</span>
            <input
              type="date"
              value={to}
              onChange={(event) => {
                setTo(event.currentTarget.value);
                invalidate();
              }}
            />
          </label>
          <button type="submit" className="primary" disabled={!file || invalid !== null || busy}>
            Compare
          </button>
        </div>
        {invalid && <p className="hint">{invalid}</p>}
      </form>
      <p role="status" className="status">
        {busy && 'Comparing...'}
      </p>
      {current && 'failure' in current && <ErrorMessage failure={current.failure} />}
      {current && 'result' in current && <Result result={current.result} />}
    </section>
  );
}

function Result({ result }: { result: Reconciliation }) {
  const differing = result.days.filter((day) => day.differences.length > 0);
  const matching = result.days.filter((day) => day.differences.length === 0);
  const days = (list: ReconcileDay[]) => (
    <Paged items={list} size={PAGE_DAYS}>
      {(shown) => shown.map((day) => <DayResult key={day.day} day={day} />)}
    </Paged>
  );

  return (
    <>
      {result.match ? (
        <div className="notice notice-ok" role="status">
          <strong>Match.</strong> The dashboard agrees with the portal for all {result.days.length} days checked.
        </div>
      ) : (
        <div className="notice notice-error" role="alert">
          <strong>Does not match.</strong> {differing.length} of {result.days.length} days differ.
        </div>
      )}
      {result.days.length <= PAGE_DAYS ? (
        days(result.days)
      ) : (
        <>
          {differing.length > 0 && (
            <Group title={`Days that differ (${differing.length})`} open>
              {days(differing)}
            </Group>
          )}
          {matching.length > 0 && <Group title={`Matching days (${matching.length})`}>{days(matching)}</Group>}
        </>
      )}
    </>
  );
}

function DayResult({ day }: { day: ReconcileDay }) {
  const differs = day.differences.length > 0;
  const unexpected = day.differences.includes('unexpected_data');

  return (
    <div className="day">
      <TableScroll>
        <table>
          <caption>
            {day.day}{' '}
            <span className={`badge ${differs ? 'badge-differs' : 'badge-match'}`}>{differs ? 'Differs' : 'Match'}</span>
          </caption>
          <thead>
            <tr>
              <th scope="col">Measure</th>
              <th scope="col" className="number">
                Portal
              </th>
              <th scope="col" className="number">
                Dashboard
              </th>
            </tr>
          </thead>
          <tbody>
            {METRICS.map((metric) => {
              const wrong = unexpected || day.differences.includes(metric);
              const show = (value: number) => (metric === 'commission_minor' ? formatZar(value) : value);
              return (
                <tr key={metric} className={wrong ? 'changed' : undefined}>
                  <th scope="row">{METRIC_LABELS[metric]}</th>
                  <td className="number">{day.portal ? show(day.portal[metric]) : 'not in file'}</td>
                  <td className="number">
                    {show(day.dashboard[metric])}
                    {wrong && <span className="tag">differs</span>}
                  </td>
                </tr>
              );
            })}
          </tbody>
        </table>
      </TableScroll>
      {day.missing && <p className="hint">The dashboard has no data for this day.</p>}
      {unexpected && <p className="hint">The dashboard has data for this day, but the portal file does not list it.</p>}
    </div>
  );
}
