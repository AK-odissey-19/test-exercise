import { useEffect, useState } from 'react';
import { fetchSummary, type CampaignRow } from './api';
import { ErrorMessage } from './ErrorMessage';
import { formatZar } from './money';
import { TableScroll } from './Paged';
import { toFailure, type Failure } from './state';

interface Props {
  day: string;
  onDayChange: (day: string) => void;
  /** Increases after an import, so the table is loaded again. */
  dataVersion: number;
}

type Loaded = { key: string; rows: CampaignRow[] } | { key: string; failure: Failure };

export function CampaignSection({ day, onDayChange, dataVersion }: Props) {
  const [reload, setReload] = useState(0);
  const [loaded, setLoaded] = useState<Loaded | null>(null);
  const key = `${day}|${dataVersion}|${reload}`;

  useEffect(() => {
    if (!day) return;
    const controller = new AbortController();
    fetchSummary(day, controller.signal).then(
      (rows) => {
        if (!controller.signal.aborted) setLoaded({ key, rows });
      },
      (error: unknown) => {
        if (!controller.signal.aborted) setLoaded({ key, failure: toFailure(error, false) });
      },
    );
    return () => controller.abort();
  }, [day, key]);

  // Numbers loaded for another day or before the last import are never shown.
  const current = day && loaded?.key === key ? loaded : null;

  return (
    <section aria-labelledby="campaign-heading">
      <h2 id="campaign-heading">2. Campaigns for a day</h2>
      <div className="row">
        <label className="field">
          <span>Day</span>
          <input type="date" value={day} onChange={(event) => onDayChange(event.currentTarget.value)} />
        </label>
        <button type="button" onClick={() => setReload((value) => value + 1)} disabled={!day}>
          Refresh
        </button>
      </div>
      {!day && <p>Choose a day to see the numbers shown on the dashboard.</p>}
      {day && !current && <p role="status">Loading...</p>}
      {current && 'failure' in current && <ErrorMessage failure={current.failure} />}
      {current && 'rows' in current && <CampaignTable day={day} rows={current.rows} />}
    </section>
  );
}

function CampaignTable({ day, rows }: { day: string; rows: CampaignRow[] }) {
  if (rows.length === 0) return <p>There is no Northbank data for {day}.</p>;

  const total = rows.reduce(
    (sum, row) => ({
      registrations: sum.registrations + row.registrations,
      first_deposits: sum.first_deposits + row.first_deposits,
      commission_minor: sum.commission_minor + row.commission_minor,
    }),
    { registrations: 0, first_deposits: 0, commission_minor: 0 },
  );

  return (
    <TableScroll>
      <table>
        <caption>Northbank, {day}</caption>
        <thead>
          <tr>
            <th scope="col">Campaign</th>
            <th scope="col" className="number">
              Registrations
            </th>
            <th scope="col" className="number">
              First deposits
            </th>
            <th scope="col" className="number">
              Commission
            </th>
          </tr>
        </thead>
        <tbody>
          {rows.map((row) => (
            <tr key={row.campaign ?? 'unassigned'} className={row.campaign === null ? 'unassigned' : undefined}>
              <th scope="row">
                {row.campaign === null ? 'Unassigned (unknown tracking codes)' : `Campaign ${row.campaign}`}
              </th>
              <td className="number">{row.registrations}</td>
              <td className="number">{row.first_deposits}</td>
              <td className="number">{formatZar(row.commission_minor)}</td>
            </tr>
          ))}
        </tbody>
        <tfoot>
          <tr>
            <th scope="row">Total</th>
            <td className="number">{total.registrations}</td>
            <td className="number">{total.first_deposits}</td>
            <td className="number">{formatZar(total.commission_minor)}</td>
          </tr>
        </tfoot>
      </table>
    </TableScroll>
  );
}
