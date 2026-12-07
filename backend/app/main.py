"""Familiendashboard – Web-API und Auslieferung der PWA.

Starten (im Ordner backend):
    uvicorn app.main:create_app --factory --host 0.0.0.0 --port 8080
"""

import sqlite3
from datetime import date, datetime, timedelta
from zoneinfo import ZoneInfo

from starlette.applications import Starlette
from starlette.exceptions import HTTPException
from starlette.requests import Request
from starlette.responses import JSONResponse
from starlette.routing import Mount, Route
from starlette.staticfiles import StaticFiles

from . import db
from .calendar import CalendarSource, DemoCalendar, Event
from .config import Settings
from .images import image_for, load_rules


# --- Hilfen -----------------------------------------------------------------

def _conn(request: Request) -> sqlite3.Connection:
    return request.app.state.conn


def current_profile(request: Request) -> dict:
    """Wer fragt? Vorläufig über den Header X-Profile-Id.

    ACHTUNG: Das ist noch keine echte Anmeldung. Bevor die App über den
    Cloudflare Tunnel von außen erreichbar ist, kommt eine Anmeldung mit
    Eltern-PIN und Sitzungs-Cookie (siehe README, Fahrplan).
    """
    raw = request.headers.get("x-profile-id", "")
    if not raw.isdigit():
        raise HTTPException(401, "Profil fehlt")
    row = _conn(request).execute("SELECT * FROM profiles WHERE id = ?", (int(raw),)).fetchone()
    if row is None:
        raise HTTPException(401, "Unbekanntes Profil")
    return dict(row)


def require_parent(request: Request) -> dict:
    profile = current_profile(request)
    if profile["role"] != "parent":
        raise HTTPException(403, "Nur für Eltern")
    return profile


async def _json(request: Request) -> dict:
    try:
        body = await request.json()
    except ValueError:
        raise HTTPException(400, "Ungültiges JSON")
    if not isinstance(body, dict):
        raise HTTPException(400, "JSON-Objekt erwartet")
    return body


def _today(request: Request) -> date:
    return datetime.now(ZoneInfo(request.app.state.settings.timezone)).date()


# --- Allgemein ----------------------------------------------------------------

async def health(request: Request) -> JSONResponse:
    return JSONResponse({"status": "ok"})


async def list_profiles(request: Request) -> JSONResponse:
    profiles = db.rows(_conn(request).execute("SELECT id, name, role, avatar, color FROM profiles ORDER BY role DESC, id"))
    return JSONResponse(profiles)


# --- Kalender -------------------------------------------------------------------

def _event_for_parent(e: Event, notes: dict, image: str) -> dict:
    n = notes.get(e.id, {})
    return {
        "id": e.id, "title": e.title, "image": image,
        "start": e.start.isoformat(), "end": e.end.isoformat(), "all_day": e.all_day,
        "location": e.location, "description": e.description, "calendar": e.calendar,
        "profile_ids": e.profile_ids,
        "note": n.get("note", ""), "bring": n.get("bring", ""), "pickup": n.get("pickup", ""),
    }


def _event_for_child(e: Event, image: str, today: date) -> dict:
    # Kinder bekommen nur, was sie ohne Lesen brauchen.
    return {
        "id": e.id, "title": e.title, "image": image,
        "start": e.start.isoformat(), "all_day": e.all_day,
        "sleeps": (e.start.date() - today).days,   # "noch X Mal schlafen"
    }


async def calendar(request: Request) -> JSONResponse:
    profile = current_profile(request)
    try:
        days = max(1, min(31, int(request.query_params.get("days", "7"))))
    except ValueError:
        raise HTTPException(400, "days muss eine Zahl sein")
    today = _today(request)
    source: CalendarSource = request.app.state.calendar
    events = [e for e in source.events(today, today + timedelta(days=days))]
    rules = load_rules(_conn(request))

    if profile["role"] == "child":
        mine = [e for e in events if e.concerns(profile["id"]) and e.calendar == "familie"]
        return JSONResponse([_event_for_child(e, image_for(e.title, rules), today) for e in mine])

    notes = {r["event_id"]: dict(r) for r in _conn(request).execute("SELECT * FROM event_notes")}
    return JSONResponse([_event_for_parent(e, notes, image_for(e.title, rules)) for e in events])


async def save_event_note(request: Request) -> JSONResponse:
    require_parent(request)
    event_id = request.path_params["event_id"]
    body = await _json(request)
    values = {k: str(body.get(k, "")).strip() for k in ("note", "bring", "pickup")}
    conn = _conn(request)
    conn.execute(
        "INSERT INTO event_notes (event_id, note, bring, pickup) VALUES (:id, :note, :bring, :pickup) "
        "ON CONFLICT(event_id) DO UPDATE SET note = :note, bring = :bring, pickup = :pickup",
        {"id": event_id, **values},
    )
    conn.commit()
    return JSONResponse({"event_id": event_id, **values})


# --- Einkaufsliste ----------------------------------------------------------------

def _shopping_item(conn: sqlite3.Connection, item_id: int) -> dict:
    row = conn.execute("SELECT * FROM shopping_items WHERE id = ?", (item_id,)).fetchone()
    if row is None:
        raise HTTPException(404, "Eintrag nicht gefunden")
    item = dict(row)
    item["done"] = bool(item["done"])
    return item


async def list_shopping(request: Request) -> JSONResponse:
    require_parent(request)
    items = db.rows(_conn(request).execute("SELECT * FROM shopping_items ORDER BY done, created_at DESC, id DESC"))
    for item in items:
        item["done"] = bool(item["done"])
    return JSONResponse(items)


async def add_shopping(request: Request) -> JSONResponse:
    profile = require_parent(request)
    body = await _json(request)
    title = str(body.get("title", "")).strip()
    if not title:
        raise HTTPException(400, "title fehlt")
    conn = _conn(request)
    cur = conn.execute(
        "INSERT INTO shopping_items (title, quantity, added_by) VALUES (?, ?, ?)",
        (title[:200], str(body.get("quantity", "")).strip()[:50], profile["name"]),
    )
    conn.commit()
    return JSONResponse(_shopping_item(conn, cur.lastrowid), status_code=201)


async def update_shopping(request: Request) -> JSONResponse:
    require_parent(request)
    item_id = request.path_params["item_id"]
    conn = _conn(request)
    _shopping_item(conn, item_id)
    body = await _json(request)
    if "done" in body:
        done = bool(body["done"])
        conn.execute(
            "UPDATE shopping_items SET done = ?, done_at = CASE WHEN ? THEN datetime('now') END WHERE id = ?",
            (int(done), int(done), item_id),
        )
    for key in ("title", "quantity"):
        if key in body:
            conn.execute(f"UPDATE shopping_items SET {key} = ? WHERE id = ?", (str(body[key]).strip(), item_id))
    conn.commit()
    return JSONResponse(_shopping_item(conn, item_id))


async def delete_shopping(request: Request) -> JSONResponse:
    require_parent(request)
    conn = _conn(request)
    item_id = request.path_params["item_id"]
    _shopping_item(conn, item_id)
    conn.execute("DELETE FROM shopping_items WHERE id = ?", (item_id,))
    conn.commit()
    return JSONResponse({"deleted": item_id})


async def clear_done_shopping(request: Request) -> JSONResponse:
    require_parent(request)
    conn = _conn(request)
    n = conn.execute("DELETE FROM shopping_items WHERE done = 1").rowcount
    conn.commit()
    return JSONResponse({"deleted": n})


# --- Budget -------------------------------------------------------------------------

def _month(request: Request) -> str:
    month = request.query_params.get("month") or _today(request).strftime("%Y-%m")
    try:
        datetime.strptime(month, "%Y-%m")
    except ValueError:
        raise HTTPException(400, "month im Format JJJJ-MM")
    return month


async def budget_summary(request: Request) -> JSONResponse:
    require_parent(request)
    month = _month(request)
    categories = db.rows(_conn(request).execute(
        """
        SELECT c.id, c.name, c.monthly_limit_cents,
               COALESCE(SUM(e.amount_cents), 0) AS spent_cents
        FROM budget_categories c
        LEFT JOIN expenses e ON e.category_id = c.id AND substr(e.spent_on, 1, 7) = ?
        GROUP BY c.id ORDER BY c.name
        """,
        (month,),
    ))
    for c in categories:
        limit = c["monthly_limit_cents"]
        c["ratio"] = round(c["spent_cents"] / limit, 3) if limit else 0
        c["warning"] = c["ratio"] >= 0.8
    total_limit = sum(c["monthly_limit_cents"] for c in categories)
    total_spent = sum(c["spent_cents"] for c in categories)
    return JSONResponse({
        "month": month, "categories": categories,
        "total_limit_cents": total_limit, "total_spent_cents": total_spent,
    })


async def list_expenses(request: Request) -> JSONResponse:
    require_parent(request)
    month = _month(request)
    expenses = db.rows(_conn(request).execute(
        "SELECT e.*, c.name AS category FROM expenses e JOIN budget_categories c ON c.id = e.category_id "
        "WHERE substr(e.spent_on, 1, 7) = ? ORDER BY e.spent_on DESC, e.id DESC",
        (month,),
    ))
    return JSONResponse(expenses)


async def add_expense(request: Request) -> JSONResponse:
    profile = require_parent(request)
    body = await _json(request)
    conn = _conn(request)
    try:
        category_id = int(body["category_id"])
        amount_cents = int(body["amount_cents"])
    except (KeyError, TypeError, ValueError):
        raise HTTPException(400, "category_id und amount_cents (ganze Zahl in Cent) nötig")
    if amount_cents == 0:
        raise HTTPException(400, "Betrag darf nicht 0 sein")
    if conn.execute("SELECT 1 FROM budget_categories WHERE id = ?", (category_id,)).fetchone() is None:
        raise HTTPException(400, "Unbekannte Kategorie")
    spent_on = str(body.get("spent_on") or _today(request).isoformat())
    try:
        date.fromisoformat(spent_on)
    except ValueError:
        raise HTTPException(400, "spent_on im Format JJJJ-MM-TT")
    cur = conn.execute(
        "INSERT INTO expenses (category_id, amount_cents, description, spent_on, created_by) VALUES (?, ?, ?, ?, ?)",
        (category_id, amount_cents, str(body.get("description", "")).strip()[:200], spent_on, profile["id"]),
    )
    conn.commit()
    row = conn.execute("SELECT * FROM expenses WHERE id = ?", (cur.lastrowid,)).fetchone()
    return JSONResponse(dict(row), status_code=201)


async def add_category(request: Request) -> JSONResponse:
    require_parent(request)
    body = await _json(request)
    name = str(body.get("name", "")).strip()
    try:
        limit = int(body.get("monthly_limit_cents", 0))
    except (TypeError, ValueError):
        raise HTTPException(400, "monthly_limit_cents muss eine ganze Zahl sein")
    if not name or limit < 0:
        raise HTTPException(400, "name und ein Limit >= 0 nötig")
    conn = _conn(request)
    try:
        cur = conn.execute("INSERT INTO budget_categories (name, monthly_limit_cents) VALUES (?, ?)", (name, limit))
    except sqlite3.IntegrityError:
        raise HTTPException(409, "Kategorie gibt es schon")
    conn.commit()
    return JSONResponse({"id": cur.lastrowid, "name": name, "monthly_limit_cents": limit}, status_code=201)


# --- App ---------------------------------------------------------------------------

async def http_error(request: Request, exc: HTTPException) -> JSONResponse:
    return JSONResponse({"error": exc.detail}, status_code=exc.status_code)


def create_app(settings: Settings | None = None, calendar_source: CalendarSource | None = None) -> Starlette:
    settings = settings or Settings.from_env()
    conn = db.connect(settings.db_path)
    db.init_db(conn, settings.seed_file)

    if calendar_source is None:
        ids = {role: [r["id"] for r in conn.execute("SELECT id FROM profiles WHERE role = ? ORDER BY id", (role,))]
               for role in ("child", "parent")}
        calendar_source = DemoCalendar(settings.timezone, ids["child"], ids["parent"])

    api = [
        Route("/health", health),
        Route("/profiles", list_profiles),
        Route("/calendar", calendar),
        Route("/calendar/{event_id}/note", save_event_note, methods=["PUT"]),
        Route("/shopping", list_shopping),
        Route("/shopping", add_shopping, methods=["POST"]),
        Route("/shopping/done", clear_done_shopping, methods=["DELETE"]),
        Route("/shopping/{item_id:int}", update_shopping, methods=["PATCH"]),
        Route("/shopping/{item_id:int}", delete_shopping, methods=["DELETE"]),
        Route("/budget", budget_summary),
        Route("/budget/expenses", list_expenses),
        Route("/budget/expenses", add_expense, methods=["POST"]),
        Route("/budget/categories", add_category, methods=["POST"]),
    ]
    routes = [Mount("/api", routes=api)]
    if settings.frontend_dir.exists():
        routes.append(Mount("/", app=StaticFiles(directory=settings.frontend_dir, html=True)))

    app = Starlette(routes=routes, exception_handlers={HTTPException: http_error})
    app.state.settings = settings
    app.state.conn = conn
    app.state.calendar = calendar_source
    return app

