FROM python:3.13-slim

ENV PYTHONDONTWRITEBYTECODE=1 PYTHONUNBUFFERED=1
WORKDIR /srv

COPY requirements.txt .
RUN pip install --no-cache-dir --root-user-action=ignore -r requirements.txt

COPY pytest.ini .
COPY reconcile reconcile
COPY tests tests

USER nobody
EXPOSE 8000
CMD ["uvicorn", "reconcile.api:app", "--host", "0.0.0.0", "--port", "8000"]
