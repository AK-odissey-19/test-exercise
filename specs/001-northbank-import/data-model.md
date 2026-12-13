# Data model

Existing table `partner_reports` is unchanged (unique partner, day, code).

New migration:
- `partner_report_imports`: id; partner (string); file_name (string); file_sha256 (char 64; hash of the parsed rows sorted by day and code); row_count (int); forced (bool); imported_at (timestamptz).
- `partner_report_day_hashes`: partner (string); day (date); day_sha256 (char 64; hash of the day's parsed rows
  sorted by code); primary key (partner, day, day_sha256). Every successful import run, unchanged ones included,
  records each day of its file; previews and refused or failed runs record nothing.

Field rules (input row): day DD/MM/YYYY and a real date; code non-empty; registrations and first_deposits
non-negative integers; commission `-?\d+\.\d{2}`; day not after today (Africa/Johannesburg); code trimmed, at most 255 characters, no control or format characters (Cc, Cf) and no space other than U+0020;
(day, code) unique within a file. Counts at most 2147483647; each commission and each day's total of absolute
commission at most 9007199254740991 minor units. File at most 5 MB. Blank lines are ignored. Campaign: NB-A=101, NB-B=202, else null.
