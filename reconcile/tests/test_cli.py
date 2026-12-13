import pytest

from reconcile import __main__ as cli

from .fakes import BROKEN, HEADER, MATCHING, PORTAL, Dashboard, row


@pytest.fixture
def portal(tmp_path):
    path = tmp_path / "portal.csv"
    path.write_text(PORTAL)
    return str(path)


def test_match_exits_0(portal, capsys):
    assert cli.main([portal], Dashboard().transport) == 0
    out = capsys.readouterr().out
    assert "2026-06-02" in out
    assert out.splitlines()[-1] == "MATCH: 2 days checked"


def test_mismatch_exits_1_and_names_the_values(portal, capsys):
    days = MATCHING | {"2026-06-03": [row(101, 5, 0, -5)]}
    assert cli.main([portal], Dashboard(days).transport) == 1
    out = capsys.readouterr().out
    assert "registrations portal=4 dashboard=5" in out
    assert "commission_minor portal=0 dashboard=-5" in out
    assert out.splitlines()[-1] == "MISMATCH: 1 of 2 days differ"


def test_missing_day_exits_1(portal, capsys):
    assert cli.main([portal], Dashboard({}).transport) == 1
    assert "no dashboard rows" in capsys.readouterr().out


def test_range_with_unexpected_data_exits_1(portal, capsys):
    days = MATCHING | {"2026-06-04": [row(None, 1, 0, 0)]}
    argv = [portal, "--from", "2026-06-02", "--to", "2026-06-04"]
    assert cli.main(argv, Dashboard(days).transport) == 1
    assert "unexpected_data" in capsys.readouterr().out


def test_url_and_partner_options(portal):
    dashboard = Dashboard()
    cli.main([portal, "--url", "http://other:9000", "--partner", "p"], dashboard.transport)
    url = dashboard.requests[0].url
    assert (url.host, url.port, url.params["partner"]) == ("other", 9000, "p")


def test_url_defaults_to_the_environment(portal, monkeypatch):
    monkeypatch.setenv("DASHBOARD_URL", "http://from-env:1234")
    dashboard = Dashboard()
    cli.main([portal], dashboard.transport)
    assert dashboard.requests[0].url.host == "from-env"


def check_exit_2(argv, capsys, dashboard=None):
    dashboard = dashboard or Dashboard()
    assert cli.main(argv, dashboard.transport) == 2
    captured = capsys.readouterr()
    assert "MATCH" not in captured.out
    assert captured.err.startswith("could not check: ")


@pytest.mark.parametrize("name", BROKEN)
def test_unusable_dashboard_exits_2(portal, capsys, name):
    check_exit_2([portal], capsys, Dashboard(reply=BROKEN[name]))


def test_unexpected_crash_exits_2_not_1(portal, capsys):
    def explode(request):
        raise RuntimeError("boom")

    check_exit_2([portal], capsys, Dashboard(reply=explode))


@pytest.mark.parametrize("url", ["not a url", "ftp://app", "http://[", ""])
def test_bad_url_exits_2(portal, capsys, url):
    assert cli.main([portal, "--url", url]) == 2
    assert "MATCH" not in capsys.readouterr().out


@pytest.mark.parametrize(
    "content", [HEADER, "nonsense", PORTAL + "2026-06-03,4,0,0.00\n"],
    ids=["no_rows", "header", "duplicate_day"],
)
def test_bad_portal_file_exits_2(tmp_path, capsys, content):
    path = tmp_path / "bad.csv"
    path.write_text(content)
    check_exit_2([str(path)], capsys)


def test_unreadable_file_exits_2(tmp_path, capsys):
    check_exit_2([str(tmp_path / "absent.csv")], capsys)


@pytest.mark.parametrize(
    "extra",
    [["--from", "2026-06-01"], ["--from", "junk", "--to", "2026-06-02"],
     ["--from", "2026-06-02", "--to", "2026-06-01"]],
)
def test_bad_range_exits_2(portal, capsys, extra):
    check_exit_2([portal, *extra], capsys)


def test_missing_argument_exits_2():
    with pytest.raises(SystemExit) as raised:
        cli.main([])
    assert raised.value.code == 2
