"""Kalenderquellen.

Heute gibt es nur eine Demo-Quelle. Als Nächstes kommt die Anbindung an den
gemeinsamen Google-Kalender "Familie" (siehe README, Abschnitt Fahrplan).
Jede Quelle liefert Event-Objekte; die API bereitet sie je Rolle auf.
"""

from dataclasses import dataclass, field
from datetime import date, datetime, time, timedelta
from typing import Protocol
from zoneinfo import ZoneInfo


@dataclass
class Event:
    id: str
    title: str
    start: datetime
    end: datetime
    all_day: bool = False
    location: str = ""
    description: str = ""
    calendar: str = "familie"              # "familie" oder "privat"
    profile_ids: list[int] = field(default_factory=list)  # leer = ganze Familie

    def concerns(self, profile_id: int) -> bool:
        return not self.profile_ids or profile_id in self.profile_ids


class CalendarSource(Protocol):
    def events(self, start: date, end: date) -> list[Event]: ...


class DemoCalendar:
    """Beispieltermine rund um den heutigen Tag, damit die Oberfläche etwas zeigt."""

    def __init__(self, tz: str, child_ids: list[int], parent_ids: list[int]):
        self.tz = ZoneInfo(tz)
        self.child_ids = child_ids
        self.parent_ids = parent_ids

    def _at(self, day: date, hour: int, minute: int = 0) -> datetime:
        return datetime.combine(day, time(hour, minute), self.tz)

    def events(self, start: date, end: date) -> list[Event]:
        today = datetime.now(self.tz).date()
        kid1 = self.child_ids[:1]
        parent1 = self.parent_ids[:1]
        demo: list[Event] = []
        for offset in range(0, 7):
            d = today + timedelta(days=offset)
            if d.weekday() < 5:
                demo.append(Event(f"kita-{d}", "Kita", self._at(d, 8), self._at(d, 15),
                                  location="Kita", profile_ids=kid1,
                                  description="Brotdose und Wechselsachen"))
        demo += [
            Event(f"schwimmen-{today}", "Schwimmkurs", self._at(today, 16), self._at(today, 17),
                  location="Hallenbad", profile_ids=kid1, description="Badesachen, Handtuch"),
            Event(f"oma-{today + timedelta(days=1)}", "Besuch bei Oma",
                  self._at(today + timedelta(days=1), 15), self._at(today + timedelta(days=1), 18),
                  location="Bei Oma", description="Kuchen mitbringen"),
            Event(f"zahnarzt-{today + timedelta(days=2)}", "Zahnarzt",
                  self._at(today + timedelta(days=2), 10), self._at(today + timedelta(days=2), 10, 30),
                  location="Praxis", calendar="privat", profile_ids=parent1),
            Event(f"geburtstag-{today + timedelta(days=4)}", "Kindergeburtstag",
                  self._at(today + timedelta(days=4), 14), self._at(today + timedelta(days=4), 17),
                  description="Geschenk besorgen"),
        ]
        return sorted((e for e in demo if start <= e.start.date() < end), key=lambda e: e.start)
