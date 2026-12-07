from app.images import image_for, DEFAULT_RULES


def test_health(client):
    assert client.get("/api/health").json() == {"status": "ok"}


def test_profiles_seeded(client):
    roles = sorted(p["role"] for p in client.get("/api/profiles").json())
    assert roles == ["child", "child", "parent", "parent"]


def test_calendar_needs_profile(client):
    assert client.get("/api/calendar").status_code == 401


def test_child_calendar_is_reduced(client, profiles):
    events = client.get("/api/calendar", headers=profiles["child"]).json()
    assert events, "Demo-Kalender sollte Termine liefern"
    for e in events:
        assert set(e) == {"id", "title", "image", "start", "all_day", "sleeps"}
        assert e["sleeps"] >= 0


def test_child_does_not_see_private_events(client, profiles):
    titles = [e["title"] for e in client.get("/api/calendar", headers=profiles["child"]).json()]
    assert "Zahnarzt" not in titles


def test_parent_calendar_has_details_and_notes(client, profiles):
    events = client.get("/api/calendar", headers=profiles["parent"]).json()
    target = events[0]
    assert "location" in target and "description" in target
    r = client.put(f"/api/calendar/{target['id']}/note", headers=profiles["parent"],
                   json={"bring": "Turnbeutel", "pickup": "Elternteil 2"})
    assert r.status_code == 200
    again = next(e for e in client.get("/api/calendar", headers=profiles["parent"]).json() if e["id"] == target["id"])
    assert again["bring"] == "Turnbeutel" and again["pickup"] == "Elternteil 2"


def test_shopping_is_parent_only(client, profiles):
    assert client.get("/api/shopping", headers=profiles["child"]).status_code == 403


def test_shopping_flow(client, profiles):
    h = profiles["parent"]
    item = client.post("/api/shopping", headers=h, json={"title": "Milch", "quantity": "2"}).json()
    assert item["title"] == "Milch" and item["done"] is False
    assert client.patch(f"/api/shopping/{item['id']}", headers=h, json={"done": True}).json()["done"] is True
    assert client.delete("/api/shopping/done", headers=h).json() == {"deleted": 1}
    assert client.get("/api/shopping", headers=h).json() == []


def test_shopping_rejects_empty_title(client, profiles):
    assert client.post("/api/shopping", headers=profiles["parent"], json={"title": "  "}).status_code == 400


def test_budget_summary_and_warning(client, profiles):
    h = profiles["parent"]
    summary = client.get("/api/budget?month=2026-12", headers=h).json()
    cat = next(c for c in summary["categories"] if c["name"] == "Drogerie")   # Limit 80 €
    r = client.post("/api/budget/expenses", headers=h,
                    json={"category_id": cat["id"], "amount_cents": 6500, "spent_on": "2026-12-03"})
    assert r.status_code == 201
    cat = next(c for c in client.get("/api/budget?month=2026-12", headers=h).json()["categories"]
               if c["name"] == "Drogerie")
    assert cat["spent_cents"] == 6500 and cat["warning"] is True
    assert client.get("/api/budget?month=2027-01", headers=h).json()["total_spent_cents"] == 0


def test_budget_is_parent_only(client, profiles):
    assert client.get("/api/budget", headers=profiles["child"]).status_code == 403


def test_image_rules():
    assert image_for("Kita Sommerfest", DEFAULT_RULES) == "🏫"
    assert image_for("Etwas ganz anderes", DEFAULT_RULES) == "📅"
