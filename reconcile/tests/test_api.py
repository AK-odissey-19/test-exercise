import httpx
import pytest
from fastapi.testclient import TestClient

from reconcile import api

from .fakes import BROKEN, HEADER, MATCHING, PORTAL, Dashboard, row


@pytest.fixture
def post():
    def send(dashboard=None, portal=PORTAL, **form):
        dashboard = dashboard or Dashboard()

        def client():
            with httpx.Client(base_url="http://dashboard", transport=dashboard.transport) as c:
                yield c

        api.app.dependency_overrides[api.dashboard_client] = client
        content = portal.encode() if isinstance(portal, str) else portal
        return TestClient(api.app).post(
            "/reconcile", files={"file": ("portal.csv", content)}, data=form
        )

    yield send
    api.app.dependency_overrides.clear()


def totals(registrations, first_deposits, commission_minor):
    return {
        "registrations": registrations,
        "first_deposits": first_deposits,
        "commission_minor": commission_minor,
    }


def test_health():
    assert TestClient(api.app).get("/health").status_code == 200


def test_match(post):
    dashboard = Dashboard()
    response = post(dashboard)
    assert response.status_code == 200
    assert response.json() == {
        "match": True,
        "days": [
            {"day": "2026-06-02", "portal": totals(18, 3, 16970),
             "dashboard": totals(18, 3, 16970), "differences": []},
            {"day": "2026-06-03", "portal": totals(4, 0, 0),
             "dashboard": totals(4, 0, 0), "differences": []},
        ],
    }
    assert [(r.url.path, dict(r.url.params)) for r in dashboard.requests] == [
        ("/reports/partners-summary", {"partner": "northbank_za", "day": "2026-06-02"}),
        ("/reports/partners-summary", {"partner": "northbank_za", "day": "2026-06-03"}),
    ]


def test_partner_is_passed_through(post):
    dashboard = Dashboard()
    post(dashboard, partner="other & co")
    assert dashboard.requests[0].url.params["partner"] == "other & co"


def test_mismatch_lists_the_differing_measures(post):
    # The state after initial.csv only.
    stale = MATCHING | {"2026-06-02": [row(None, 3, 1, 2000), row(101, 15, 3, 17345)]}
    result = post(Dashboard(stale)).json()
    assert result["match"] is False
    assert result["days"][0]["dashboard"] == totals(18, 4, 19345)
    assert result["days"][0]["differences"] == ["first_deposits", "commission_minor"]
    assert result["days"][1]["differences"] == []


def test_one_minor_unit_is_a_mismatch(post):
    days = MATCHING | {"2026-06-03": [row(101, 4, 0, 1)]}
    assert post(Dashboard(days)).json()["match"] is False


def test_missing_day(post):
    result = post(Dashboard({"2026-06-02": MATCHING["2026-06-02"]})).json()
    assert result["match"] is False
    assert result["days"][1] == {
        "day": "2026-06-03",
        "portal": totals(4, 0, 0),
        "dashboard": totals(0, 0, 0),
        "differences": ["registrations", "first_deposits", "commission_minor"],
        "missing": True,
    }


def test_missing_day_is_a_mismatch_even_when_the_portal_reports_zeros(post):
    result = post(Dashboard({}), portal=HEADER + "2026-06-02,0,0,0.00\n").json()
    assert result["match"] is False
    assert result["days"][0]["missing"] is True


def test_range_accepts_empty_days_and_checks_each_one(post):
    dashboard = Dashboard()
    result = post(dashboard, **{"from": "2026-06-01", "to": "2026-06-04"}).json()
    assert result["match"] is True
    assert [d["day"] for d in result["days"]] == [f"2026-06-0{n}" for n in (1, 2, 3, 4)]
    assert result["days"][0] == {
        "day": "2026-06-01", "portal": None, "dashboard": totals(0, 0, 0),
        "differences": [], "missing": True,
    }
    assert len(dashboard.requests) == 4


@pytest.mark.parametrize("extra", [row(None, 1, 0, 0), row(101, 0, 0, 0)])
def test_range_reports_unexpected_data(post, extra):
    result = post(
        Dashboard(MATCHING | {"2026-06-04": [extra]}),
        **{"from": "2026-06-01", "to": "2026-06-04"},
    ).json()
    assert result["match"] is False
    assert result["days"][3]["portal"] is None
    assert result["days"][3]["differences"] == ["unexpected_data"]


def test_portal_days_outside_the_range_are_still_checked(post):
    result = post(Dashboard({}), **{"from": "2026-07-01", "to": "2026-07-01"}).json()
    assert result["match"] is False
    assert [d["day"] for d in result["days"]] == ["2026-06-02", "2026-06-03", "2026-07-01"]


def test_range_of_400_days_is_allowed(post):
    response = post(**{"from": "2026-01-01", "to": "2027-02-04"})
    assert response.status_code == 200
    assert len(response.json()["days"]) == 400


def test_empty_range_fields_mean_no_range(post):
    response = post(**{"from": "", "to": ""})
    assert response.status_code == 200
    assert len(response.json()["days"]) == 2


@pytest.mark.parametrize(
    "form",
    [
        {"from": "2026-06-01"},
        {"to": "2026-06-01"},
        {"from": "2026-06-02", "to": "2026-06-01"},
        {"from": "2026-01-01", "to": "2027-02-05"},
        {"from": "01/06/2026", "to": "2026-06-02"},
        {"from": "20260601", "to": "20260602"},
    ],
)
def test_bad_range(post, form):
    dashboard = Dashboard()
    response = post(dashboard, **form)
    assert response.status_code == 422
    assert response.json()["message"]
    assert dashboard.requests == []


@pytest.mark.parametrize(
    "portal",
    [HEADER, "nonsense", PORTAL + "2026-06-02,18,3,169.70\n", b"\xff\xfe",
     PORTAL.encode() + b"\n" * (5 * 1024 * 1024)],
    ids=["no_rows", "header", "duplicate_day", "not_utf8", "too_large"],
)
def test_bad_portal_file(post, portal):
    dashboard = Dashboard()
    response = post(dashboard, portal=portal)
    assert response.status_code == 422
    assert set(response.json()) == {"message"}
    assert dashboard.requests == []


def test_missing_upload_uses_the_same_error_shape():
    response = TestClient(api.app).post("/reconcile")
    assert response.status_code == 422
    assert set(response.json()) == {"message"}


@pytest.mark.parametrize("name", BROKEN)
def test_unusable_dashboard_is_502_never_a_result(post, name):
    response = post(Dashboard(reply=BROKEN[name]))
    assert response.status_code == 502
    assert set(response.json()) == {"message"}


def test_failure_on_a_later_day_gives_no_partial_result(post):
    def reply(request):
        day = request.url.params["day"]
        if day == "2026-06-02":
            return httpx.Response(200, json={"data": MATCHING[day]})
        return httpx.Response(500)

    response = post(Dashboard(reply=reply))
    assert response.status_code == 502
    assert "2026-06-03" in response.json()["message"]
