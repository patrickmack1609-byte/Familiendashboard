import pytest
from starlette.testclient import TestClient

from app.config import Settings
from app.main import create_app


@pytest.fixture()
def client(tmp_path):
    settings = Settings(db_path=tmp_path / "test.db", frontend_dir=tmp_path / "kein-frontend",
                        seed_file=None, timezone="Europe/Berlin")
    with TestClient(create_app(settings)) as c:
        yield c


@pytest.fixture()
def profiles(client):
    data = client.get("/api/profiles").json()
    parent = next(p for p in data if p["role"] == "parent")
    child = next(p for p in data if p["role"] == "child")
    return {"parent": {"X-Profile-Id": str(parent["id"])}, "child": {"X-Profile-Id": str(child["id"])}}
