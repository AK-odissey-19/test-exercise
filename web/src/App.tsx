import { useState } from 'react';
import { CampaignSection } from './CampaignSection';
import { ImportSection } from './ImportSection';
import { ReconcileSection } from './ReconcileSection';

export function App() {
  const [day, setDay] = useState('');
  const [dataVersion, setDataVersion] = useState(0);

  return (
    <main>
      <h1>Northbank ZA reports</h1>
      <ImportSection
        onImported={(firstDay) => {
          setDataVersion((version) => version + 1);
          if (firstDay) setDay(firstDay);
        }}
      />
      <CampaignSection day={day} onDayChange={setDay} dataVersion={dataVersion} />
      <ReconcileSection dataVersion={dataVersion} />
    </main>
  );
}
