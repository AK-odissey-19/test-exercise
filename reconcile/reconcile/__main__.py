"""python -m reconcile <portal.csv>; exit 0 match, 1 mismatch, 2 could not check."""

import argparse
import sys
from pathlib import Path

from . import core
from .api import dashboard_url


def _describe(day: dict) -> str:
    differences = day["differences"]
    if not differences:
        return "ok (empty)" if day["portal"] is None else "ok"
    if differences == ["unexpected_data"]:
        values = " ".join(f"{m}={day['dashboard'][m]}" for m in core.MEASURES)
        return f"DIFF unexpected_data: not in the portal file, dashboard has {values}"
    text = "DIFF " + ", ".join(
        f"{m} portal={day['portal'][m]} dashboard={day['dashboard'][m]}" for m in differences
    )
    return text + " (no dashboard rows)" if day.get("missing") else text


def main(argv: list[str] | None = None, transport=None) -> int:
    parser = argparse.ArgumentParser(prog="python -m reconcile", description=__doc__)
    parser.add_argument("portal", help="portal CSV: day,registrations,first_deposits,commission_zar")
    parser.add_argument("--url", default=dashboard_url(), help="dashboard base URL (env DASHBOARD_URL)")
    parser.add_argument("--partner", default="northbank_za")
    parser.add_argument("--from", dest="start", metavar="YYYY-MM-DD")
    parser.add_argument("--to", dest="end", metavar="YYYY-MM-DD")
    args = parser.parse_args(argv)

    # Python exits 1 on an uncaught exception, which here would read as "mismatch",
    # so every failure has to be turned into 2.
    try:
        range_days = core.parse_range(args.start, args.end)
        portal = core.parse_portal(Path(args.portal).read_bytes())
        with core.dashboard_client(args.url, transport) as client:
            result = core.reconcile(client, args.partner, portal, range_days)
    except Exception as error:
        print(f"could not check: {error}", file=sys.stderr)
        return 2

    days = result["days"]
    for day in days:
        print(day["day"], _describe(day))
    if result["match"]:
        print(f"MATCH: {len(days)} days checked")
        return 0
    print(f"MISMATCH: {sum(bool(d['differences']) for d in days)} of {len(days)} days differ")
    return 1


if __name__ == "__main__":
    sys.exit(main())
