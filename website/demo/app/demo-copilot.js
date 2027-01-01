// Aufgenommen mit tools/website/demo/copilot-drehbuch.php: Antworten der App auf die Demo-Daten, die KI ist ein Drehbuch.
window.DEMO_COPILOT = {
    "eltern": [
        {
            "frage": "Wie hoch ist der Schuldenstand aller Kredite zum 01.01.2028?",
            "werkzeug": "schulden",
            "eingabe": {
                "tag": "2028-01-01"
            },
            "items": [
                {
                    "type": "me",
                    "text": "Wie hoch ist der Schuldenstand aller Kredite zum 01.01.2028?",
                    "files": []
                },
                {
                    "type": "ai",
                    "text": "Am 01.01.2028 sind es zusammen **15.508,12 €**, also rund 6.562 € weniger als heute.\n\n- Autokredit: 5.554,04 € (heute 9.310,94 €, abbezahlt 08/2029)\n- Ratenkredit Küche: 597,30 € (heute 2.422,20 €, abbezahlt 06/2028)\n- Studienkredit: 9.356,78 € (heute 10.336,86 €, abbezahlt 07/2036)\n\nGerechnet mit den Raten und Zinsen, die jetzt eingetragen sind. Sondertilgungen kommen dazu, sobald ihr sie eintragt.",
                    "sources": [
                        "Schulden"
                    ]
                }
            ],
            "sieht_nach": [
                "Schulden"
            ],
            "stichworte": "schuld|kredit|restschuld|tilg"
        },
        {
            "frage": "Wofür haben wir diesen Monat am meisten ausgegeben?",
            "werkzeug": "ausgaben",
            "eingabe": {
                "von": "2026-12-01",
                "bis": "2026-12-31"
            },
            "items": [
                {
                    "type": "me",
                    "text": "Wofür haben wir diesen Monat am meisten ausgegeben?",
                    "files": []
                },
                {
                    "type": "ai",
                    "text": "Im Dezember habt ihr bisher **788,50 €** in 17 Einträgen ausgegeben. Am meisten:\n\n- Medizinische Leistungen: 248,10 €\n- Freizeit: 198,26 €\n- Lebensmittel: 185,68 €\n\nBei den medizinischen Leistungen stecken die Rechnungen vom Kinderarzt und vom Hautarzt drin. Fixkosten wie Miete zählen hier nicht mit, die stehen in der Budgetplanung.",
                    "sources": [
                        "Ausgaben"
                    ]
                }
            ],
            "sieht_nach": [
                "Ausgaben"
            ],
            "stichworte": "ausgegeben|ausgaben|wofür"
        },
        {
            "frage": "Was steht nächste Woche an?",
            "werkzeug": "termine",
            "eingabe": {
                "von": "2027-01-04",
                "bis": "2027-01-10"
            },
            "items": [
                {
                    "type": "me",
                    "text": "Was steht nächste Woche an?",
                    "files": []
                },
                {
                    "type": "ai",
                    "text": "Nächste Woche ist einiges los:\n\n- **Montag, 4. Januar**: Kindergeburtstag um 14:00 Uhr (alle)\n- **Dienstag, 5. Januar**: Krabbelgruppe um 09:30 Uhr (Adrian)\n- **Donnerstag, 7. Januar**: Schwimmkurs um 16:00 Uhr (Lena)\n- **Samstag, 9. Januar**: Wochenmarkt um 09:00 Uhr (alle)\n\nDazu geht Lena an 5 Tagen von 8 bis 15 Uhr in die Kita. Für den Kindergeburtstag am Montag steht in der Notiz: Geschenk besorgen.",
                    "sources": [
                        "Kalender"
                    ]
                }
            ],
            "sieht_nach": [
                "Kalender"
            ],
            "stichworte": "termin|steht.*an|nächste woche|vorhaben|kalender"
        },
        {
            "frage": "Wie sieht die Budgetplanung für Januar aus?",
            "werkzeug": "budget_monate",
            "eingabe": {
                "von": "2027-01",
                "bis": "2027-01"
            },
            "items": [
                {
                    "type": "me",
                    "text": "Wie sieht die Budgetplanung für Januar aus?",
                    "files": []
                },
                {
                    "type": "ai",
                    "text": "Für den Januar plant die App **5.746,32 €** Einnahmen und **5.138,69 €** Ausgaben. Es bleiben voraussichtlich **607,63 €** übrig.\n\nDie größten Posten:\n\n- Wohnen: 1.187,50 €\n- Versicherung: 996,24 €\n- Auto: 620,00 €",
                    "sources": [
                        "Budgetplanung"
                    ]
                }
            ],
            "sieht_nach": [
                "Budgetplanung"
            ],
            "stichworte": "budget|übrig|einnahmen|planung"
        },
        {
            "frage": "Welche Arztrechnungen haben wir dieses Jahr noch nicht eingereicht?",
            "werkzeug": "gesundheit",
            "eingabe": {
                "jahr": 2026
            },
            "items": [
                {
                    "type": "me",
                    "text": "Welche Arztrechnungen haben wir dieses Jahr noch nicht eingereicht?",
                    "files": []
                },
                {
                    "type": "ai",
                    "text": "Noch nicht eingereicht sind 5 Rechnungen über zusammen **129,19 €**:\n\n- Hustensaft für Adrian: 12,95 €\n- Zuzahlung Physiotherapie für Kathrin: 20,00 €\n- Nasenspray für Herbert: 8,49 €\n- Kinderarzt Rechnung für Lena: 64,30 €\n- Apotheke für Adrian: 23,45 €\n\nEingereicht und noch ohne Antwort ist die Hautarzt-Rechnung über 118,80 €. Ob sich Einreichen lohnt oder die Beitragsrückerstattung besser ist, rechnet der Bereich „Gesundheit“ je Person.",
                    "sources": [
                        "Gesundheit"
                    ]
                }
            ],
            "sieht_nach": [
                "Gesundheit"
            ],
            "stichworte": "arzt|eingereicht|einreich|gesundheit|versicherung zahlt"
        },
        {
            "frage": "Was bekommen wir bei der Steuererklärung 2026 ungefähr zurück?",
            "werkzeug": "steuer",
            "eingabe": {
                "jahr": 2026
            },
            "items": [
                {
                    "type": "me",
                    "text": "Was bekommen wir bei der Steuererklärung 2026 ungefähr zurück?",
                    "files": []
                },
                {
                    "type": "ai",
                    "text": "Die App schätzt für 2026 eine **Rückerstattung von etwa 2.545,00 €** bei gemeinsamer Veranlagung (getrennt wären es nur 904,00 €).\n\n- Werbungskosten: 2.250,36 €, vor allem die Fahrten ins Büro\n- Außergewöhnliche Belastungen: 247,99 € aus Arzt- und Apothekenrechnungen\n\nOffen ist noch ein Eintrag ohne Steuerart: der Beitrag fürs Kinderturnen. Das ist eine Schätzung, keine Steuerberatung.",
                    "sources": [
                        "Steuererklärung"
                    ]
                }
            ],
            "sieht_nach": [
                "Steuererklärung"
            ],
            "stichworte": "steuer|finanzamt|zurück"
        },
        {
            "frage": "Was gibt es nächste Woche zu essen?",
            "werkzeug": "essensplan",
            "eingabe": {
                "von": "2027-01-04",
                "bis": "2027-01-08"
            },
            "items": [
                {
                    "type": "me",
                    "text": "Was gibt es nächste Woche zu essen?",
                    "files": []
                },
                {
                    "type": "ai",
                    "text": "Laut Essensplan gibt es:\n\n- Montag: Nudelauflauf (mittags)\n- Dienstag: Kartoffelsuppe\n- Mittwoch: Ofengemüse\n- Donnerstag: Pfannkuchen (mittags)\n- Freitag: Tacos\n\nIn der Kita bekommt Lena am Montag Linseneintopf mit Würstchen und Banane.",
                    "sources": [
                        "Essensplan"
                    ]
                }
            ],
            "sieht_nach": [
                "Essensplan"
            ],
            "stichworte": "essen|kochen|gericht|speiseplan"
        },
        {
            "frage": "Trage ab Februar Musikschule für Lena mit 38 € im Monat ein",
            "werkzeug": "fixkosten_anlegen",
            "eingabe": {
                "name": "Musikschule Lena",
                "betrag_euro": 38,
                "art": "ausgabe",
                "kostenart": "Kinder",
                "rhythmus": "monat",
                "ab_monat": "2027-02",
                "aufteilung": "auswahl",
                "personen": [
                    3
                ],
                "annahmen": [
                    "Kostenart „Kinder“ angenommen"
                ]
            },
            "items": [
                {
                    "type": "me",
                    "text": "Trage ab Februar Musikschule für Lena mit 38 € im Monat ein",
                    "files": []
                },
                {
                    "type": "action",
                    "id": 116,
                    "title": "Neue Fixkosten-Position",
                    "lines": [
                        [
                            "Bezeichnung",
                            "Musikschule Lena"
                        ],
                        [
                            "Betrag",
                            "38,00 € monatlich"
                        ],
                        [
                            "Ab",
                            "Februar 2027"
                        ],
                        [
                            "Bis",
                            "unbefristet"
                        ],
                        [
                            "Kostenart",
                            "Kinder"
                        ],
                        [
                            "Aufteilung",
                            "nur Lena"
                        ],
                        [
                            "Angenommen",
                            "Kostenart „Kinder“ angenommen"
                        ]
                    ],
                    "status": "offen"
                },
                {
                    "type": "ai",
                    "text": "Ich habe es vorbereitet. Bitte prüfen und auf „Speichern“ tippen.",
                    "sources": []
                }
            ],
            "sieht_nach": [],
            "stichworte": "fixkosten|musikschule|vertrag|im monat"
        },
        {
            "frage": "Wir zahlen am 15. März 2.000 € Sondertilgung auf den Autokredit",
            "werkzeug": "kredit_aendern",
            "eingabe": {
                "id": 1,
                "sondertilgung": {
                    "tag": "2027-03-15",
                    "betrag_euro": 2000
                }
            },
            "items": [
                {
                    "type": "me",
                    "text": "Wir zahlen am 15. März 2.000 € Sondertilgung auf den Autokredit",
                    "files": []
                },
                {
                    "type": "action",
                    "id": 117,
                    "title": "Kredit ändern: Autokredit",
                    "lines": [
                        [
                            "Sondertilgung",
                            "2.000,00 € am 15.03.2027"
                        ],
                        [
                            "Restschuld heute",
                            "9.310,94 € (unverändert)"
                        ],
                        [
                            "Abbezahlt am",
                            "01.01.2029 (bisher 01.08.2029)"
                        ]
                    ],
                    "status": "offen"
                },
                {
                    "type": "ai",
                    "text": "Auf der Karte siehst du, wie sich Restschuld und Ende des Autokredits damit ändern. Ich habe es vorbereitet. Bitte prüfen und auf „Speichern“ tippen.",
                    "sources": []
                }
            ],
            "sieht_nach": [],
            "stichworte": "sondertilgung"
        },
        {
            "frage": "Trag am Freitag, 15. Januar um 16 Uhr Friseur für Lena ein",
            "werkzeug": "termin_anlegen",
            "eingabe": {
                "titel": "Friseur",
                "tag": "2027-01-15",
                "uhrzeit": "16:00",
                "ende": "16:30",
                "personen": [
                    3
                ],
                "annahmen": [
                    "Dauer 30 Minuten angenommen"
                ]
            },
            "items": [
                {
                    "type": "me",
                    "text": "Trag am Freitag, 15. Januar um 16 Uhr Friseur für Lena ein",
                    "files": []
                },
                {
                    "type": "action",
                    "id": 118,
                    "title": "Neuer Termin",
                    "lines": [
                        [
                            "Titel",
                            "Friseur"
                        ],
                        [
                            "Wann",
                            "15.01.2027, 16:00 bis 16:30 Uhr"
                        ],
                        [
                            "Für",
                            "Lena"
                        ],
                        [
                            "Angenommen",
                            "Dauer 30 Minuten angenommen"
                        ]
                    ],
                    "status": "offen"
                },
                {
                    "type": "ai",
                    "text": "Ich habe es vorbereitet. Bitte prüfen und auf „Speichern“ tippen.",
                    "sources": []
                }
            ],
            "sieht_nach": [],
            "stichworte": "trag.*(friseur|uhr)|friseur|termin ein"
        },
        {
            "frage": "Setz Milch, Bananen und Windeln auf die Einkaufsliste",
            "werkzeug": "listeneintraege_anlegen",
            "eingabe": {
                "liste_id": 1,
                "eintraege": [
                    {
                        "titel": "Milch",
                        "menge": "2 Liter"
                    },
                    {
                        "titel": "Bananen"
                    },
                    {
                        "titel": "Windeln"
                    }
                ],
                "annahmen": [
                    "Bei der Milch 2 Liter angenommen, wie sonst auch"
                ]
            },
            "items": [
                {
                    "type": "me",
                    "text": "Setz Milch, Bananen und Windeln auf die Einkaufsliste",
                    "files": []
                },
                {
                    "type": "action",
                    "id": 119,
                    "title": "Auf die Liste „Einkaufsliste“",
                    "lines": [
                        [
                            "Eintrag",
                            "Milch (2 Liter)"
                        ],
                        [
                            "Eintrag",
                            "Bananen"
                        ],
                        [
                            "Eintrag",
                            "Windeln"
                        ],
                        [
                            "Angenommen",
                            "Bei der Milch 2 Liter angenommen, wie sonst auch"
                        ]
                    ],
                    "status": "offen"
                },
                {
                    "type": "ai",
                    "text": "Ich habe es vorbereitet. Bitte prüfen und auf „Speichern“ tippen.",
                    "sources": []
                }
            ],
            "sieht_nach": [],
            "stichworte": "einkaufsliste|liste|milch|kaufen"
        },
        {
            "frage": "Plane für Freitag Abend Lasagne ein",
            "werkzeug": "essen_eintragen",
            "eingabe": {
                "tag": "2027-01-08",
                "mahlzeit": "abend",
                "gericht": "Lasagne"
            },
            "items": [
                {
                    "type": "me",
                    "text": "Plane für Freitag Abend Lasagne ein",
                    "files": []
                },
                {
                    "type": "action",
                    "id": 120,
                    "title": "Essen eintragen",
                    "lines": [
                        [
                            "Tag",
                            "08.01.2027"
                        ],
                        [
                            "Mahlzeit",
                            "Abendessen"
                        ],
                        [
                            "Gericht",
                            "🍝 Lasagne"
                        ]
                    ],
                    "status": "offen"
                },
                {
                    "type": "ai",
                    "text": "Am Freitag steht bisher Tacos im Plan, die Lasagne kommt dazu. Ich habe es vorbereitet. Bitte prüfen und auf „Speichern“ tippen.",
                    "sources": []
                }
            ],
            "sieht_nach": [],
            "stichworte": "lasagne|plane|essensplan ein"
        },
        {
            "frage": "Die Versicherung hat für Kathrins Hautarzt-Rechnung 118,80 € erstattet",
            "werkzeug": "erstattung_eintragen",
            "eingabe": {
                "id": 184,
                "erstattet_euro": 118.8
            },
            "items": [
                {
                    "type": "me",
                    "text": "Die Versicherung hat für Kathrins Hautarzt-Rechnung 118,80 € erstattet",
                    "files": []
                },
                {
                    "type": "action",
                    "id": 121,
                    "title": "Erstattung eintragen",
                    "lines": [
                        [
                            "Rechnung",
                            "Hautarzt Rechnung"
                        ],
                        [
                            "Rechnungsbetrag",
                            "118,80 €"
                        ],
                        [
                            "Für",
                            "Kathrin"
                        ],
                        [
                            "Behandelt am",
                            "11.12.2026"
                        ],
                        [
                            "Erstattet",
                            "118,80 €"
                        ],
                        [
                            "Eingereicht",
                            "ja"
                        ]
                    ],
                    "status": "offen"
                },
                {
                    "type": "ai",
                    "text": "Damit ist die Rechnung voll erstattet und zählt nicht mehr für die Steuer. Ich habe es vorbereitet. Bitte prüfen und auf „Speichern“ tippen.",
                    "sources": []
                }
            ],
            "sieht_nach": [],
            "stichworte": "erstattet|erstattung"
        },
        {
            "frage": "Stell bei Herbert den Kalender auf die Wochenansicht",
            "werkzeug": "einstellung_aendern",
            "eingabe": {
                "einstellung": "kalender_grundansicht",
                "wert": "woche",
                "personen": [
                    2
                ]
            },
            "items": [
                {
                    "type": "me",
                    "text": "Stell bei Herbert den Kalender auf die Wochenansicht",
                    "files": []
                },
                {
                    "type": "action",
                    "id": 122,
                    "title": "Einstellung ändern",
                    "lines": [
                        [
                            "Einstellung",
                            "Grundansicht des Kalenders"
                        ],
                        [
                            "Neu",
                            "Woche"
                        ],
                        [
                            "Für",
                            "Herbert"
                        ],
                        [
                            "Wirkt",
                            "auf dem Smartphone und allen weiteren Geräten der Person, sobald die App dort neu geöffnet wird"
                        ]
                    ],
                    "status": "offen"
                },
                {
                    "type": "ai",
                    "text": "Herbert sieht die Woche, sobald er die App das nächste Mal öffnet. Umstellen kann er es danach jederzeit selbst. Ich habe es vorbereitet. Bitte prüfen und auf „Speichern“ tippen.",
                    "sources": []
                }
            ],
            "sieht_nach": [],
            "stichworte": "ansicht|einstell|dunkel|hell|design"
        },
        {
            "frage": "",
            "werkzeug": "ausgabe_anlegen",
            "eingabe": {
                "beschreibung": "Bäckerei Sonnenkorn",
                "betrag_euro": 12.4,
                "kategorie_id": 1,
                "tag": "2026-12-31",
                "beleg_dateien": [
                    23
                ]
            },
            "items": [
                {
                    "type": "me",
                    "text": "",
                    "files": [
                        {
                            "name": "Foto 1.jpg",
                            "pdf": false
                        }
                    ]
                },
                {
                    "type": "action",
                    "id": 123,
                    "title": "Neue Ausgabe",
                    "lines": [
                        [
                            "Beschreibung",
                            "Bäckerei Sonnenkorn"
                        ],
                        [
                            "Betrag",
                            "12,40 €"
                        ],
                        [
                            "Kategorie",
                            "Lebensmittel"
                        ],
                        [
                            "Tag",
                            "31.12.2026"
                        ],
                        [
                            "Für",
                            "ganze Familie"
                        ],
                        [
                            "Beleg",
                            "Foto 1.jpg wird abgelegt"
                        ]
                    ],
                    "status": "offen"
                },
                {
                    "type": "ai",
                    "text": "Auf dem Kassenzettel stehen Brezen, Brot, Semmeln und Apfelkuchen für zusammen 12,40 €. Das Foto wird beim Speichern als Beleg abgelegt. Ich habe es vorbereitet. Bitte prüfen und auf „Speichern“ tippen.",
                    "sources": []
                }
            ],
            "sieht_nach": [],
            "stichworte": "kassenzettel|bon|beleg"
        },
        {
            "frage": "Trag mein Gehalt aus dem Verdienstnachweis ein",
            "werkzeug": "gehalt_eintragen",
            "eingabe": {
                "person_id": 1,
                "monat": "2026-12",
                "brutto_euro": 7121.67,
                "netto_euro": 4186.35,
                "nachweis_dateien": [
                    24
                ],
                "steuerbrutto_euro": 7121.67,
                "lohnsteuer_euro": 1496.5
            },
            "items": [
                {
                    "type": "me",
                    "text": "Trag mein Gehalt aus dem Verdienstnachweis ein",
                    "files": [
                        {
                            "name": "Verdienstnachweis Dezember.pdf",
                            "pdf": true
                        }
                    ]
                },
                {
                    "type": "action",
                    "id": 124,
                    "title": "Gehalt eintragen",
                    "lines": [
                        [
                            "Für",
                            "Kathrin"
                        ],
                        [
                            "Monat",
                            "Dezember 2026"
                        ],
                        [
                            "Brutto",
                            "7.121,67 €"
                        ],
                        [
                            "Netto",
                            "4.186,35 €"
                        ],
                        [
                            "Lohnsteuer",
                            "1.496,50 €"
                        ],
                        [
                            "Verdienstnachweis",
                            "Verdienstnachweis Dezember.pdf wird abgelegt"
                        ]
                    ],
                    "status": "offen"
                },
                {
                    "type": "ai",
                    "text": "Aus dem Verdienstnachweis: brutto 7.121,67 €, ausgezahlt 4.186,35 €, Lohnsteuer 1.496,50 €. Die PDF wird beim Speichern als Verdienstnachweis abgelegt. Ich habe es vorbereitet. Bitte prüfen und auf „Speichern“ tippen.",
                    "sources": []
                }
            ],
            "sieht_nach": [],
            "stichworte": "gehalt|verdienst|lohn"
        }
    ],
    "kinder": [
        {
            "frage": "Was machen wir morgen?",
            "werkzeug": "kalender",
            "eingabe": {
                "von": "2027-01-01",
                "bis": "2027-01-01"
            },
            "items": [
                {
                    "type": "me",
                    "text": "Was machen wir morgen?",
                    "files": []
                },
                {
                    "type": "ai",
                    "text": "⛷️🏔️ Morgen fahrt ihr alle zusammen in den Skiurlaub. Den ganzen Tag!",
                    "sources": [
                        "Kalender"
                    ]
                }
            ]
        },
        {
            "frage": "Wann ist wieder Schwimmkurs?",
            "werkzeug": "kalender",
            "eingabe": {
                "von": "2026-12-31",
                "bis": "2027-01-30",
                "suche": "Schwimm"
            },
            "items": [
                {
                    "type": "me",
                    "text": "Wann ist wieder Schwimmkurs?",
                    "files": []
                },
                {
                    "type": "ai",
                    "text": "🏊‍♀️💦 Dein Schwimmkurs ist heute, um vier Uhr am Nachmittag. Pack schon mal deine Badesachen!",
                    "sources": [
                        "Kalender"
                    ]
                }
            ]
        },
        {
            "frage": "Ich wünsche mir ein Pferd",
            "werkzeug": "wunsch",
            "eingabe": {
                "art": "herzenswunsch",
                "titel": "ein Pferd",
                "bild": "🐴"
            },
            "items": [
                {
                    "type": "me",
                    "text": "Ich wünsche mir ein Pferd",
                    "files": []
                },
                {
                    "type": "action",
                    "id": 125,
                    "title": "ein Pferd",
                    "lines": [
                        [
                            "Bild",
                            "🐴"
                        ],
                        [
                            "Wann",
                            ""
                        ]
                    ],
                    "status": "offen"
                },
                {
                    "type": "ai",
                    "text": "🐴 Ein Pferd! Soll ich den Wunsch an Mama und Papa schicken?",
                    "sources": []
                }
            ]
        },
        {
            "frage": "Ich will mal wieder Kaiserschmarrn essen",
            "werkzeug": "wunsch",
            "eingabe": {
                "art": "essen",
                "titel": "Kaiserschmarrn",
                "bild": "🥞",
                "wann": "bald"
            },
            "items": [
                {
                    "type": "me",
                    "text": "Ich will mal wieder Kaiserschmarrn essen",
                    "files": []
                },
                {
                    "type": "action",
                    "id": 126,
                    "title": "Kaiserschmarrn",
                    "lines": [
                        [
                            "Bild",
                            "🥞"
                        ],
                        [
                            "Wann",
                            "irgendwann"
                        ]
                    ],
                    "status": "offen"
                },
                {
                    "type": "ai",
                    "text": "🥞 Lecker! Soll ich das an Mama und Papa schicken?",
                    "sources": []
                }
            ]
        },
        {
            "frage": "Bist du ein Mensch?",
            "werkzeug": null,
            "eingabe": null,
            "items": [
                {
                    "type": "me",
                    "text": "Bist du ein Mensch?",
                    "files": []
                },
                {
                    "type": "ai",
                    "text": "🤖💡 Nein, ich bin ein Computer-Programm. Ich kann dir deinen Kalender vorlesen und deine Wünsche an Mama und Papa schicken.",
                    "sources": []
                }
            ]
        },
        {
            "frage": "Erzähl mir einen Witz",
            "werkzeug": null,
            "eingabe": null,
            "items": [
                {
                    "type": "me",
                    "text": "Erzähl mir einen Witz",
                    "files": []
                },
                {
                    "type": "ai",
                    "text": "🙂📅 Dabei kann ich dir nicht helfen. Ich kenne deinen Kalender und schicke Wünsche an Mama und Papa. Frag doch Mama oder Papa nach einem Witz!",
                    "sources": []
                }
            ]
        }
    ]
};
