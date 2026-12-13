import os

from fastapi import Depends, FastAPI, File, Form, UploadFile
from fastapi.exceptions import RequestValidationError
from fastapi.responses import JSONResponse

from . import core

MAX_FILE_BYTES = 5 * 1024 * 1024
DEFAULT_DASHBOARD_URL = "http://app:8000"

app = FastAPI(title="Northbank reconciliation")


def dashboard_url() -> str:
    return os.environ.get("DASHBOARD_URL") or DEFAULT_DASHBOARD_URL


def dashboard_client():
    with core.dashboard_client(dashboard_url()) as client:
        yield client


def _error(status: int, message: str) -> JSONResponse:
    return JSONResponse({"message": message}, status_code=status)


@app.exception_handler(core.InputError)
def bad_input(request, error):
    return _error(422, str(error))


@app.exception_handler(RequestValidationError)
def bad_request(request, error):
    return _error(422, "; ".join(f"{e['loc'][-1]}: {e['msg']}" for e in error.errors()))


@app.exception_handler(core.DashboardError)
def bad_dashboard(request, error):
    return _error(502, str(error))


@app.get("/health")
def health():
    return {"status": "ok"}


# A plain def: FastAPI runs it in a thread, so a slow dashboard does not block /health.
@app.post("/reconcile")
def reconcile(
    file: UploadFile = File(),
    partner: str = Form("northbank_za"),
    start: str | None = Form(None, alias="from"),
    end: str | None = Form(None, alias="to"),
    client=Depends(dashboard_client),
):
    range_days = core.parse_range(start, end)
    content = file.file.read(MAX_FILE_BYTES + 1)
    if len(content) > MAX_FILE_BYTES:
        raise core.InputError("portal file is larger than 5 MB")
    return core.reconcile(client, partner, core.parse_portal(content), range_days)
