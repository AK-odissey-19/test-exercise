"""Compare portal daily totals with the public dashboard endpoint.

Deliberately independent of the importer: it reads only the portal file and the
endpoint. Money is integer minor units from the text onwards.
"""

import csv
import io
import re
from dataclasses import asdict, dataclass, fields
from datetime import date

import httpx

HEADER = ["day", "registrations", "first_deposits", "commission_zar"]
MAX_RANGE_DAYS = 400


class InputError(ValueError):
    """The portal file or the requested range cannot be used."""


class DashboardError(Exception):
    """The dashboard gave no trustworthy answer, so nothing can be concluded."""


@dataclass(frozen=True)
class Totals:
    registrations: int = 0
    first_deposits: int = 0
    commission_minor: int = 0


MEASURES = [f.name for f in fields(Totals)]


def parse_day(value: str) -> date:
    if not re.fullmatch(r"[0-9]{4}-[0-9]{2}-[0-9]{2}", value):
        raise InputError(f"day '{value}' is not YYYY-MM-DD")
    try:
        return date.fromisoformat(value)
    except ValueError:
        raise InputError(f"day '{value}' is not a real date") from None


def parse_range(start: str | None, end: str | None) -> list[date]:
    """Every day from start to end inclusive; no days when neither is given."""
    if not start and not end:
        return []
    if not start or not end:
        raise InputError("give both from and to, or neither")
    first, last = parse_day(start).toordinal(), parse_day(end).toordinal()
    if first > last:
        raise InputError("from is after to")
    if last - first + 1 > MAX_RANGE_DAYS:
        raise InputError(f"range is longer than {MAX_RANGE_DAYS} days")
    return [date.fromordinal(n) for n in range(first, last + 1)]


def _parse_row(row: list[str]) -> tuple[date, Totals]:
    if len(row) != len(HEADER):
        raise InputError(f"expected {len(HEADER)} fields, got {len(row)}")
    day, registrations, first_deposits, commission = row
    day = parse_day(day)
    for name, value in (("registrations", registrations), ("first_deposits", first_deposits)):
        if not re.fullmatch(r"[0-9]{1,15}", value):
            raise InputError(f"{name} '{value[:40]}' is not a non-negative integer")
    if not re.fullmatch(r"-?[0-9]{1,15}\.[0-9]{2}", commission):
        raise InputError(f"commission_zar '{commission[:40]}' is not an amount like -12.34")
    # Exactly two decimals are guaranteed above, so dropping the point gives cents.
    return day, Totals(int(registrations), int(first_deposits), int(commission.replace(".", "")))


def parse_portal(content: bytes) -> dict[date, Totals]:
    try:
        text = content.decode("utf-8-sig")
    except UnicodeDecodeError:
        raise InputError("portal file is not UTF-8 text") from None

    reader = csv.reader(io.StringIO(text, newline=""), strict=True)
    days: dict[date, Totals] = {}
    try:
        if next(reader, None) != HEADER:
            raise InputError(f"header must be {','.join(HEADER)}")
        for row in reader:
            if not row:
                continue
            day, totals = _parse_row(row)
            if day in days:
                raise InputError(f"duplicate day {day}")
            days[day] = totals
    except (csv.Error, InputError) as error:
        raise InputError(f"line {reader.line_num or 1}: {error}") from None

    if not days:
        # An empty file must never be able to "match".
        raise InputError("portal file has no rows")
    return days


def dashboard_client(url: str, transport: httpx.BaseTransport | None = None) -> httpx.Client:
    # trust_env=False: a proxy injected into the container must not sit in between.
    return httpx.Client(base_url=url, transport=transport, timeout=10, trust_env=False)


def fetch_day(client: httpx.Client, partner: str, day: date) -> Totals | None:
    """Dashboard totals for one day, or None when it has no rows."""

    def fail(reason: str) -> DashboardError:
        return DashboardError(f"dashboard, {day}: {reason}")

    try:
        response = client.get(
            "/reports/partners-summary", params={"partner": partner, "day": day.isoformat()}
        )
    except httpx.HTTPError as error:
        raise fail(f"request failed ({error.__class__.__name__}: {error})") from None
    if response.status_code != 200:
        raise fail(f"HTTP {response.status_code}")
    try:
        body = response.json()
    except (ValueError, RecursionError):
        raise fail("response is not JSON") from None

    rows = body.get("data") if isinstance(body, dict) else None
    if not isinstance(rows, list):
        raise fail("response has no data list")
    for row in rows:
        # type() rather than isinstance(): true is not a count, and "1" or 1.0 is not an integer.
        if not isinstance(row, dict) or any(type(row.get(m)) is not int for m in MEASURES):
            raise fail("a row does not have integer " + ", ".join(MEASURES))
    if not rows:
        return None
    return Totals(*(sum(row[m] for row in rows) for m in MEASURES))


def reconcile(
    client: httpx.Client,
    partner: str,
    portal: dict[date, Totals],
    range_days: list[date],
) -> dict:
    """Check every portal day and every day of the range. Raises rather than report partially."""
    results = []
    for day in sorted(set(portal) | set(range_days)):
        expected = portal.get(day)
        found = fetch_day(client, partner, day)
        actual = found or Totals()

        if expected is None:
            differences = [] if found is None else ["unexpected_data"]
        elif found is None:
            # No rows confirms nothing, even where the portal reports zeros.
            differences = list(MEASURES)
        else:
            differences = [m for m in MEASURES if getattr(expected, m) != getattr(actual, m)]

        result = {
            "day": day.isoformat(),
            "portal": None if expected is None else asdict(expected),
            "dashboard": asdict(actual),
            "differences": differences,
        }
        if found is None:
            result["missing"] = True
        results.append(result)

    return {"match": not any(r["differences"] for r in results), "days": results}
