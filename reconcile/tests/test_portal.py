import pytest

from reconcile.core import InputError, Totals, parse_portal

from .fakes import HEADER, PORTAL


def test_reads_days_as_integer_minor_units():
    days = parse_portal(PORTAL.encode())
    assert {d.isoformat(): t for d, t in days.items()} == {
        "2026-06-02": Totals(18, 3, 16970),
        "2026-06-03": Totals(4, 0, 0),
    }


@pytest.mark.parametrize(
    "amount, minor",
    [("-0.75", -75), ("-0.00", 0), ("0.29", 29), ("90071992547409.93", 9007199254740993)],
)
def test_money_is_exact(amount, minor):
    (totals,) = parse_portal(f"{HEADER}2026-06-02,1,1,{amount}\n".encode()).values()
    assert totals.commission_minor == minor
    assert type(totals.commission_minor) is int


def test_accepts_bom_and_crlf():
    content = b"\xef\xbb\xbf" + PORTAL.replace("\n", "\r\n").encode()
    assert len(parse_portal(content)) == 2


@pytest.mark.parametrize(
    "content, message",
    [
        ("", "line 1: header"),
        ("day,registrations,commission_zar,first_deposits\n", "line 1: header"),
        ("Report Date,Tracking ID,Sign Ups,First Depositors,Net Commission (ZAR)\n", "line 1: header"),
        (HEADER, "no rows"),
        (HEADER + "2026-06-02,18,3\n", "line 2: expected 4 fields"),
        (HEADER + "2026-06-02,18,3,169.70,x\n", "line 2: expected 4 fields"),
        (HEADER + "02/06/2026,18,3,169.70\n", "line 2: day"),
        (HEADER + "20260602,18,3,169.70\n", "line 2: day"),
        (HEADER + "2026-02-31,18,3,169.70\n", "line 2: day"),
        (HEADER + "2026-06-02,-1,3,169.70\n", "line 2: registrations"),
        (HEADER + "2026-06-02,18,1.5,169.70\n", "line 2: first_deposits"),
        (HEADER + "2026-06-02,18,,169.70\n", "line 2: first_deposits"),
        (HEADER + "2026-06-02,١٨,3,169.70\n", "line 2: registrations"),
        (HEADER + "2026-06-02,18,3,169.7\n", "line 2: commission_zar"),
        (HEADER + "2026-06-02,18,3,+169.70\n", "line 2: commission_zar"),
        (HEADER + '2026-06-02,18,3,"1,169.70"\n', "line 2: commission_zar"),
        (HEADER + "2026-06-02,18,3,1e3\n", "line 2: commission_zar"),
        (HEADER + f"2026-06-02,{'9' * 5000},3,1.00\n", "line 2: registrations"),
        (HEADER + '2026-06-02,18,3,"169.70\n', "line 2"),
        (PORTAL + "2026-06-02,18,3,169.70\n", "line 4: duplicate day 2026-06-02"),
    ],
)
def test_rejects_a_malformed_file(content, message):
    with pytest.raises(InputError, match=message):
        parse_portal(content.encode())


def test_rejects_bytes_that_are_not_utf8():
    with pytest.raises(InputError, match="UTF-8"):
        parse_portal(b"\xff\xfe")
