# Data model

Existing table `partner_reports` is unchanged (unique partner, day, code).

New migration:
- `partner_report_imports`: id; partner (string); file_name (string); file_sha256 (char 64, indexed; hash of the parsed rows sorted by day and code); row_count (int); forced (bool); imported_at (timestamptz).
- `partner_report_days`: partner (string); day (date); import_id (FK partner_report_imports); primary key (partner, day). Updated on every applied import.

Field rules (input row): day DD/MM/YYYY and a real date; code non-empty; registrations and first_deposits
non-negative integers; commission `-?\d+\.\d{2}`; day not after today (Africa/Johannesburg); code trimmed; (day, code) unique within a file. Campaign: NB-A=101, NB-B=202, else null.
