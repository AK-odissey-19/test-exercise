"""A fake dashboard behind a mocked HTTP transport."""

import httpx

HEADER = "day,registrations,first_deposits,commission_zar\n"
# The same totals as fixtures/portal.csv.
PORTAL = HEADER + "2026-06-02,18,3,169.70\n2026-06-03,4,0,0.00\n"


def row(campaign, registrations, first_deposits, commission_minor):
    return {
        "campaign": campaign,
        "registrations": registrations,
        "first_deposits": first_deposits,
        "commission_minor": commission_minor,
    }


# Rows that add up to PORTAL, split as the dashboard would split them.
MATCHING = {
    "2026-06-02": [row(None, 2, 0, -75), row(101, 11, 2, 12045), row(202, 5, 1, 5000)],
    "2026-06-03": [row(101, 4, 0, 0)],
}


class Dashboard:
    """Serves `days`; `reply` replaces the normal answer with a broken one."""

    def __init__(self, days=None, reply=None):
        self.days = MATCHING if days is None else days
        self.reply = reply
        self.requests = []
        self.transport = httpx.MockTransport(self.handle)

    def handle(self, request):
        self.requests.append(request)
        if self.reply is not None:
            return self.reply(request)
        day = request.url.params["day"]
        return httpx.Response(200, json={"data": self.days.get(day, [])})


def refuse(request):
    raise httpx.ConnectError("connection refused", request=request)


def time_out(request):
    raise httpx.ReadTimeout("timed out", request=request)


def body(content, status=200):
    return lambda request: httpx.Response(status, content=content)


def one_row(**overrides):
    values = row(101, 18, 3, 16970) | overrides
    return lambda request: httpx.Response(200, json={"data": [values]})


# Every way the dashboard can fail to give a trustworthy answer.
BROKEN = {
    "refused": refuse,
    "timeout": time_out,
    "http_500": body(b'{"data":[]}', 500),
    "http_404": body(b"not found", 404),
    "redirect": lambda request: httpx.Response(302, headers={"location": "/login"}),
    "empty_body": body(b""),
    "html": body(b"<html>maintenance</html>"),
    "not_utf8": body(b"\xff\xfe\x00garbage"),
    "deeply_nested": body(b"[" * 100_000),
    "top_level_list": body(b"[]"),
    "no_data_key": body(b"{}"),
    "data_null": body(b'{"data":null}'),
    "data_object": body(b'{"data":{}}'),
    "row_not_object": body(b'{"data":[1]}'),
    "missing_key": body(b'{"data":[{"campaign":101,"registrations":18}]}'),
    "string_integer": one_row(commission_minor="16970"),
    "float_integer": one_row(registrations=18.0),
    "boolean_integer": one_row(first_deposits=True),
    "null_integer": one_row(commission_minor=None),
    "nan": body(
        b'{"data":[{"campaign":101,"registrations":NaN,'
        b'"first_deposits":3,"commission_minor":16970}]}'
    ),
}
