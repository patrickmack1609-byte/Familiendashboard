import re
TABS=[('index.html','Start'),('kalender.html','Kalender'),('wuensche.html','Wünsche'),('lernspiele.html','Lernspiele'),('listen.html','Listen'),('ausgaben.html','Ausgaben'),('budgetplanung.html','Budgetplanung'),('copilot.html','Copilot'),('demo.html','Demo')]
LOGO='<i aria-hidden="true"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 11.5 12 4l9 7.5"/><path d="M5.5 10v9.5h13V10"/><path d="M9.5 19.5v-5h5v5"/></svg></i>'
FAMILY_ITEMS=[('index.html','Übersicht')]+TABS[1:]+[('index.html#vergleich','Vergleich mit Store-Apps'),('index.html#konfigurator','Paket zusammenstellen')]
OTHER_ITEMS=[('produkte.html','Weitere Softwarelösungen'),('3d-druck.html','3D-Druck'),('ortung.html','Tag-Halsketten'),('ueber-mich.html','Über mich')]
def menu(cur):
    cl=lambda h:' aria-current="page"' if h==cur else ''
    fam=''.join(f'<a href="{h}"{cl(h)}>{t}</a>' for h,t in FAMILY_ITEMS)
    oth=''.join(f'<a href="{h}"{cl(h)}>{t}</a>' for h,t in OTHER_ITEMS)
    is_fam=cur not in [h for h,_ in OTHER_ITEMS]
    return f'''<details class="menu"><summary aria-label="Menü öffnen"><span></span><span></span><span></span></summary>
      <div class="menu-panel" role="navigation" aria-label="Menü"><details class="menu-group"{' open' if is_fam else ''}><summary>Familiendashboard</summary><div class="menu-sub">{fam}</div></details><hr>{oth}</div>
    </details>'''
# Logo der Appwerkstatt (Klammer-A, von Patrick am 30.12.2026 gewählt), auch als Tab-Symbol img/appwerkstatt-logo.svg
APPW_LOGO='<svg class="logo-svg" width="34" height="34" viewBox="0 0 64 64" aria-hidden="true"><defs><linearGradient id="aw-g" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="#3aa0ff"/><stop offset="1" stop-color="#8b5cf6"/></linearGradient></defs><rect width="64" height="64" rx="16" fill="url(#aw-g)"/><g fill="none" stroke="#fff" stroke-linecap="round" stroke-linejoin="round"><path d="M19 22 10 32l9 10M45 22l9 10-9 10" stroke-width="4" opacity=".75"/><path d="M24 45 32 18l8 27M27.2 36h9.6" stroke-width="5"/></g></svg>'
APPW_ICON='<link rel="icon" href="img/appwerkstatt-logo.svg" type="image/svg+xml">'
def header(cur, tabs_on=True, brand=('index.html','Familiendashboard')):
    tabs=''.join(f'<a href="{h}"{" aria-current=\"page\"" if h==cur else ""}>{t}</a>' for h,t in TABS)
    tabs_html=f'\n  <div class="tabs" aria-label="Bereiche">{tabs}</div>' if tabs_on else ''
    return f'''<header>
  <nav aria-label="Hauptnavigation">
    <a class="logo" href="{brand[0]}">{APPW_LOGO}{brand[1]}</a>
    <a class="btn" href="index.html#konfigurator">Konfigurieren</a>
    {menu(cur)}
  </nav>{tabs_html}
</header>'''
FOOTER='''<footer class="band" style="padding-block:28px">
  <div class="wrap">
    <span>© 2026 Familiendashboard · Patrick Mack, Landshut</span>
    <nav aria-label="Rechtliches"><a href="impressum.html">Impressum</a><a href="datenschutz.html">Datenschutz</a><a href="index.html#konfigurator">Anfrage</a></nav>
  </div>
</footer>'''
VIDJS='''<script>
{const m=document.querySelector('details.menu');if(m){document.addEventListener('click',e=>{if(m.open&&!m.contains(e.target))m.open=false});document.addEventListener('keydown',e=>{if(e.key==='Escape'&&m.open){m.open=false;m.querySelector('summary').focus()}})}}
{const r=matchMedia('(prefers-reduced-motion: reduce)');const set=()=>{for(const v of document.querySelectorAll('video[data-auto]')){v.defaultPlaybackRate=v.playbackRate=0.6;if(r.matches){v.pause();v.controls=true}else{v.play().catch(()=>{})}}};set();r.addEventListener?.('change',set);}
</script>'''
def L(lbl,inner): return f'<figure class="shot-fig"><figcaption class="lbl-cap">{lbl}</figcaption>{inner}</figure>' if lbl else inner
LBL={'kueche':'Küchendisplay · Rundgang in der Küche','kinder':'Kinder-Tablet · Rundgang','eltern':'Eltern-Smartphone · Rundgang',
 'kueche-tag':'Küchendisplay · Tagesansicht','kueche-monat':'Küchendisplay · Monatsansicht','kueche-woche':'Küchendisplay · Wochenansicht','kueche-essen':'Küchendisplay · Essensplan','kueche-einkauf':'Küchendisplay · Einkaufsliste',
 'p-kalender':'Eltern-Smartphone · Kalender','p-wuensche':'Eltern-Smartphone · Wünsche der Kinder','p-listen':'Eltern-Smartphone · Listen und Vorlagen','p-einkauf':'Eltern-Smartphone · Einkaufsliste','p-budget':'Eltern-Smartphone · Ausgaben','p-kontoauszug':'Eltern-Smartphone · Kontoauszug einlesen',
 'p-ausgaben-steuer':'Eltern-Smartphone · Ausgaben mit Steuer-Haken','p-belege-steuer':'Eltern-Smartphone · Belegordner Steuererklärung','p-bp-monat':'Eltern-Smartphone · Budgetplanung Monat','p-bp-kredite':'Eltern-Smartphone · Budgetplanung Kredite',
 'kind-heute':'Kinder-Tablet · Mein Tag','kind-wunsch':'Kinder-Tablet · Wunsch zum Einkaufen','bp-verdienst':'Budgetplanung · Einnahmen, Verdienstnachweise',
 'p-datum':'Eltern-Smartphone · Datum aus der Monatsansicht','p-ansichten':'Eltern-Smartphone · Kalenderansicht wählen','p-mehrtaegig':'Eltern-Smartphone · Termin über mehrere Tage','p-arznei':'Eltern-Smartphone · Arzneimittel mit Steuer-Haken','kueche-ansichten':'Küchendisplay · Kalenderansicht wählen','p-steuer':'Eltern-Smartphone · Budgetplanung Steuererklärung','p-steuer-sim':'Eltern-Smartphone · Steuererklärung, Simulation','p-steuer-tage':'Eltern-Smartphone · Steuererklärung, Arbeitstage','p-gesundheit-rat':'Eltern-Smartphone · Gesundheit, Empfehlung je Person','p-gesundheit-steuer':'Eltern-Smartphone · Gesundheit, Prüfung für die Steuer','bp-steuer':'Budgetplanung · Analysen, Steuer je Person','p-gesundheit':'Eltern-Smartphone · Budgetplanung Gesundheit','p-kreditkarte':'Eltern-Smartphone · Kreditkartenabrechnung einlesen','p-laufweg':'Eltern-Smartphone · Einkaufsliste nach Laufweg','kueche-timer':'Küchendisplay · Küchen-Timer','kueche-wunsch':'Küchendisplay · Wunsch beantworten','p-kita':'Eltern-Smartphone · KiTa-Speiseplan','kueche-kita':'Küchendisplay · KiTa-Speiseplan',
 'p-ausgaben-fuer':'Eltern-Smartphone · Ausgabe für eine Person','p-ausgaben-person':'Eltern-Smartphone · Ausgaben mit Person',
 'bp-personen':'Budgetplanung · Analysen, Ausgaben je Person','bp-einkommen':'Budgetplanung · Analysen, Kosten zum Einkommen',
 'kind-spiele':'Kinder-Tablet · Lernspiele','spiel-schreiben':'Kinder-Tablet · Buchstaben schreiben','spiel-woerter':'Kinder-Tablet · Wörter schreiben',
 'p-copilot':'Eltern-Smartphone · Copilot, Frage zu den Schulden','p-copilot-steuer':'Eltern-Smartphone · Copilot, Frage zur Steuererklärung','p-copilot-karte':'Eltern-Smartphone · Copilot bereitet Fixkosten vor','p-copilot-beleg':'Eltern-Smartphone · Copilot liest einen Kassenzettel','p-copilot-einstellung':'Eltern-Smartphone · Copilot ändert eine Einstellung','p-copilot-kosten':'Eltern-Smartphone · Copilot, Kosten und Datenschutz','p-copilot-kinder':'Eltern-Smartphone · Einstellungen, Copilot für die Kinder','kind-copilot':'Kinder-Tablet · Copilot bereitet einen Wunsch vor','kind-copilot-kalender':'Kinder-Tablet · Copilot liest den Kalender vor','copilot':'Eltern-Smartphone · Copilot im Einsatz',
 'spiel-rechnen':'Kinder-Tablet · Rechnen mit Bildern','spiel-uhr':'Kinder-Tablet · Die Uhr','spiel-raetsel':'Kinder-Tablet · Rätsel'}
def vid(name,cls,alt):
    return L(LBL.get(name),_vid(name,cls,alt))
def _vid(name,cls,alt):
    return f'<div class="dev {cls}"><video data-auto autoplay muted loop playsinline preload="metadata" poster="img/poster-{name}.webp" aria-label="{alt}"><source src="video/{name}.mp4" type="video/mp4"></video></div>'
def ph(img,alt): return L(LBL.get(img),_ph(img,alt))
def _ph(img,alt): return f'<div class="dev ph"><img class="shot-ph" src="img/{img}.webp" alt="{alt}" loading="lazy" width="600" height="1266"></div>'
def dp(img,alt): return L(LBL.get(img),_dp(img,alt))
def _dp(img,alt): return f'<div class="dev dp"><img src="img/{img}.webp" alt="{alt}" loading="lazy" width="1200" height="703"></div>'
def tb(img,alt): return L(LBL.get(img),_tb(img,alt))
def _tb(img,alt): return f'<div class="dev tb"><img src="img/{img}.webp" alt="{alt}" loading="lazy" width="800" height="1000"></div>'
def chart(img,alt,w=1100,h=450): return L(LBL.get(img),_chart(img,alt,w,h))
def _chart(img,alt,w=1100,h=450): return f'<div class="chart"><img src="img/{img}.webp" alt="{alt}" loading="lazy" width="{w}" height="{h}"></div>'
def checks(items): return '<ul class="checks">'+''.join(f'<li>{i}</li>' for i in items)+'</ul>'
def row(h,p,items,pic,flip=False):
    return f'''<div class="row{' flip' if flip else ''}">
      <div class="txt"><h2>{h}</h2><p class="lead">{p}</p>{checks(items) if items else ''}</div>
      <div class="pic">{pic}</div>
    </div>'''
def cta(other):
    links=''.join(f'<a class="btn sec" href="{h}">{t}</a>' for h,t in TABS[1:] if h!=other)
    return f'''<section class="band cta-band">
  <div class="wrap">
    <h2>Passt das zu eurer Familie?</h2>
    <p class="lead"><b>Eure App wird für eure Familie gebaut, nicht von der Stange.</b> Wir entwickeln und passen sie im Auftrag für euch an: eure Namen und Profilbilder, eure Kategorien und Listen, eure Kalender und genau die Funktionen, die ihr braucht.</p>
    <p class="lead">Stellt euer Paket zusammen und schickt uns eine unverbindliche Anfrage. Die App gibt es ab 149,99 €.</p>
    <a class="btn" href="index.html#konfigurator">Zum Konfigurator</a>
    <div class="next">{links}</div>
  </div>
</section>'''
def page(fn,title,desc,search,hero_h,hero_p,hero_items,hero_media,body):
    html=f'''<!DOCTYPE html>
<html lang="de">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>{title} · Familiendashboard</title>
{APPW_ICON}
<meta name="claude:search" content="{search}">
<meta name="description" content="{desc}">
<link href="fonts/poppins.css" rel="stylesheet">
<link href="css/site.css" rel="stylesheet">
</head>
<body>
{header(fn)}
<main>
<section class="band sub-hero">
  <div class="wrap">
    <div>
      <h1>{hero_h}</h1>
      <p class="lead">{hero_p}</p>
      {checks(hero_items)}
      <div class="cta" style="display:flex;flex-wrap:wrap;gap:12px;margin-top:26px"><a class="btn" href="index.html#konfigurator">Paket zusammenstellen</a></div>
    </div>
    <div class="media">{hero_media}</div>
  </div>
</section>
{body}
{cta(fn)}
</main>
{FOOTER}
{VIDJS}
</body>
</html>
'''
    open(fn,'w').write(html)
DEMO='<p class="demo">Alle Bilder und Videos zeigen Demodaten.</p>'

page('kalender.html','Kalender','Der Familienkalender des Familiendashboards: Wochenansicht an der Küchenwand, Zusatzinfos für Eltern, Bilder für Kinder, Google-Kalender und Erinnerungen.',
 'Unterseite der Familiendashboard-Verkaufsseite zum Familienkalender. Zeigt Küchendisplay und Smartphone mit neun Kalenderansichten, mehrtägige Termine, Eltern-Kalender am Smartphone, Kinder-Ansicht in Bildern sowie Erinnerungen und Google-Kalender-Anbindung, mit Video und Bildschirmfotos aus Demodaten.',
 'Ein Kalender für die ganze Familie',
 'Alle Termine an einem Ort: an der Küchenwand für alle sichtbar, am Smartphone mit allen Details für die Eltern und in großen Bildern für die Kinder.',
 ['Neun Ansichten, eure Lieblingsansicht als Standard','Anbindung an euren Google-Kalender','Erinnerung aufs Smartphone mit „Mitnehmen“-Hinweis','Termin-Dateien vom Friseur oder Arzt übernehmen'],
 vid('kueche','dp','Video: Küchendisplay an der Wand, im Mittelpunkt der Familienkalender, dazu Einkaufsliste und Essensplan bei Bedarf'),
 f'''<section class="band">
  <div class="wrap">
    {row('Die Woche hängt an der Wand','Das Küchendisplay ist ein eigenes Gerät, das für sich allein an der Küchenwand hängt. Sein Kern ist der Familienkalender: Die Familienwoche ist als Zeitleiste immer im Blick. Neun Ansichten stehen zur Wahl, vom Tag mit Stunden bis zum Monat. Neue Termine legt ihr direkt am Display an.',
      ['Tage untereinander, Tag, mehrere Tage oder Woche mit Stunden, Woche, Monat in drei Varianten und Geburtstagskalender','Stern antippen: Diese Ansicht ist die Standardansicht, nach 90 Sekunden kehrt das Display dorthin zurück','Monat und Jahr direkt aus einer Liste wählen','Geburtstage golden mit Alter, jedes Jahr automatisch'],
      '<div style="display:grid;gap:16px">'+dp('kueche-ansichten','Auswahl der neun Kalenderansichten am Küchendisplay, Woche mit Stunden als Standard')+dp('kueche-monat','Monatsansicht am Küchendisplay mit Auswahl von Monat und Jahr')+'</div>')}
    {row('Am Smartphone mit allen Details','Eltern sehen zu jedem Termin, was mit muss, wer dabei ist und wo es stattfindet. Wer an welchem Tag im Homeoffice ist, steht gleich darüber.',
      ['Zusatzinfos wie „Brotdose und Wechselsachen“','Homeoffice je Elternteil und Wochentag','Termine antippen zum Bearbeiten, Serien einzeln oder ganz','Neue Termine landen in eurem Google-Kalender','Für Android-Smartphones: Widget mit der Woche auf dem Startbildschirm, es lädt sich von selbst neu'],
      ph('p-kalender','Eltern-Kalender am Smartphone mit Homeoffice und Terminen'),True)}
    {row('Der Kalender, wie ihr ihn mögt','Jede Familie plant anders. Am Smartphone gibt es dieselben neun Ansichten wie an der Küchenwand, und jedes Gerät merkt sich seine eigene Standardansicht.',
      ['Tage untereinander für den schnellen Überblick','Woche mit Stunden, quer wie an der Küche','Monat mit dem gewählten Tag darunter','Geburtstagskalender fürs ganze Jahr'],
      ph('p-ansichten','Auswahl der neun Kalenderansichten am Smartphone'))}
    {row('Termine eintragen in Sekunden','Ein Datum wählt ihr aus einer kleinen Monatsansicht, statt es einzutippen, und der Urlaub steht als ein Termin über alle Tage im Kalender. Schickt euch die Arztpraxis oder der Friseur einen Termin als Datei, übernimmt die App Titel, Tag, Uhrzeit und Ort. Ihr prüft nur noch und speichert.',
      ['Termine über mehrere Tage, zum Beispiel der Urlaub: Von und Bis mit Datum','Datum per Tipp in der Monatsansicht, Monat wechseln per Wischen','Termin-Dateien (.ics) direkt übernehmen','Auf Android-Smartphones öffnet sich die Datei mit der Widget-App gleich in der Familien-App','Arbeitstermine aus Outlook oder GroupWise per Weiterleitung'],
      ph('p-mehrtaegig','Termin Skiurlaub über vier Tage mit Von und Bis'),True)}
    {row('Kinder sehen ihren Tag in Bildern','Ohne lesen zu können, wissen die Kinder, was heute und morgen ansteht. Jeder Termin hat ein großes Bild und eine Uhr, und auf Wunsch liest die App ihn vor.',
      ['Heute und morgen auf einen Blick','Uhr statt Uhrzeit-Text','Auch das Essen von heute und morgen als Bild'],
      tb('kind-heute','Kinder-Ansicht mit Kita und Schwimmkurs als große Bilder'))}
    {row('Ein Küchen-Timer, den Kinder verstehen','„Alexa, sag Familienplaner: Timer 9 Minuten für die Nudeln.“ Der Timer läuft groß am Küchendisplay ab, als Torte, die immer kleiner wird. So sehen auch die Kinder, wie lange es noch dauert, ganz ohne Uhr lesen.',
      ['Bis zu sechs Timer gleichzeitig, jeder mit Namen','Torte wechselt von Grün über Orange zu Rot','Antippen zeigt die Torte groß','Stoppen per Alexa oder mit einem Tipp am Display'],
      dp('kueche-timer','Küchendisplay mit ablaufendem Küchen-Timer als Torte'),True)}
    {row('Erinnert, bevor es zu spät ist','Jeder Elternteil stellt für jeden Termin selbst ein, wie lange vorher das Smartphone erinnern soll. Die Mitteilung zeigt groß, was mitgenommen werden muss.',
      ['Vorlaufzeit frei wählbar, je Termin und Person','„MITNEHMEN: Badesachen, Handtuch“ groß in der Mitteilung','Mitteilungen auf Android und iPhone (dort nach „Zum Home-Bildschirm“)','Termine per Alexa abfragen und anlegen','Haken „Steuererklärung“ auch bei Terminen, etwa für Arztbesuche'],
      dp('kueche-woche','Wochenansicht am Küchendisplay mit Terminen und Essen'))}
    {DEMO}
  </div>
</section>''')

page('wuensche.html','Wünsche','Kinder-Wünsche im Familiendashboard: Kinder wünschen sich Einkäufe, Unternehmungen und Essen per Bild, Eltern sagen Ja oder Nein.',
 'Unterseite der Familiendashboard-Verkaufsseite zu Kinder-Wünschen. Kinder tippen auf Bilder, um sich etwas zum Einkaufen, eine Unternehmung oder ein Essen zu wünschen, Eltern werden benachrichtigt und entscheiden. Mit Video der Kinder-Ansicht und Bildschirmfotos aus Demodaten.',
 'Kinder dürfen sich etwas wünschen',
 'Kinder tippen auf ein Bild und wünschen sich etwas zum Einkaufen, eine Unternehmung oder ein Lieblingsessen. Die Eltern bekommen sofort eine Mitteilung und entscheiden mit einem Tipp.',
 ['Ganz ohne Lesen und Schreiben','Am Kinder-Tablet und am Küchendisplay','Ja trägt den Wunsch gleich an die richtige Stelle ein'],
 vid('kinder','tb','Video: Kinder-Ansicht am Tablet, Profilwahl, Tagesübersicht und Wunsch-Auswahl'),
 f'''<section class="band">
  <div class="wrap">
    {row('Wünschen mit Bildern','Drei große Knöpfe: Einkaufen, Unternehmen, Essen. Danach wählt das Kind aus Bildern, zum Beispiel Erdbeeren, Schwimmbad oder Pfannkuchen, und sagt, wann.',
      ['Lieblingssachen als Favoriten ganz vorn, gelernt aus euren Einkäufen','Zeitpunkt als Bild: heute, morgen, Wochenende, bald','Das Kind sieht, ob der Wunsch noch wartet oder erfüllt wird'],
      tb('kind-wunsch','Auswahl zum Einkaufen mit Bildern von Obst, Milch und Süßem'))}
    {row('Eltern entscheiden mit einem Tipp','Neue Wünsche erscheinen bei beiden Eltern als Mitteilung und im Menü. Ein Ja trägt den Wunsch gleich richtig ein, ein Nein beendet ihn freundlich.',
      ['Am Smartphone oder direkt am Küchendisplay, auf Wunsch mit Eltern-PIN','Einkauf: Ja setzt ihn auf die Einkaufsliste','Unternehmung: Ja trägt einen Termin in den Kalender ein','Essen: Ja plant es in den Essensplan ein, mittags oder abends','Mitteilungen aufs Smartphone, auf Android und iPhone'],
      ph('p-wuensche','Wünsche der Kinder in der Eltern-Ansicht mit Ja und Nein'),True)}
    {row('Gleich an der Küchenwand beantworten','Wer gerade in der Küche steht, sagt direkt am Küchendisplay Ja oder Nein. Ob dafür die Eltern-PIN nötig ist, stellt ihr selbst ein.',
      ['Ja und Nein mit einem Tipp','PIN-Abfrage wählbar, für alle Geräte','Der Wunsch landet gleich an der richtigen Stelle'],
      dp('kueche-wunsch','Küchendisplay mit einem Wunsch von Lena und Knöpfen Ja und Nein'))}
    {DEMO}
  </div>
</section>''')

page('lernspiele.html','Lernspiele','Lernspiele im Familiendashboard: Buchstaben und Zahlen nachspuren, Wörter schreiben, Rechnen mit Bildern, die Uhr lernen und Rätsel, alles vorgelesen.',
 'Unterseite der Familiendashboard-Verkaufsseite zu den Lernspielen am Kinder-Tablet. Kinder spuren Buchstaben, Zahlen und Wörter mit dem Finger nach, suchen Buchstaben, rechnen mit Bildern, lernen die Uhr und lösen Rätsel. Alles wird vorgelesen, mit Bildschirmfotos aus Demodaten.',
 'Spielend lernen am Kinder-Tablet',
 'Neben dem Wunsch-Stern wartet ein Knopf mit Spielen. Kinder im Vorschulalter üben dort Buchstaben, Zahlen, Rechnen und die Uhr. Die App liest jede Aufgabe vor, lesen müssen die Kinder dafür nicht.',
 ['Sieben Spiele, alles mit Bildern und Stimme','Lernstand je Kind, die Aufgaben wachsen mit','Keine Werbung, keine Käufe in der App, kein Konto bei fremden Anbietern'],
 tb('kind-spiele','Spiele-Auswahl am Kinder-Tablet mit Buchstaben, Wörtern, Zahlen, Rechnen, Uhr und Rätseln'),
 f'''<section class="band">
  <div class="wrap">
    {row('Buchstaben und Zahlen mit dem Finger','Das Kind fährt den Buchstaben vom grünen Punkt aus Strich für Strich nach. Die App sagt den Buchstaben und ein passendes Wort dazu, zum Beispiel „A wie Apfel“. Genauso geht es mit den Zahlen.',
      ['Buchstaben schreiben, Zahlen schreiben, Buchstaben finden','Großbuchstaben, wie sie Vorschulkinder zuerst lernen','Abkürzen gilt nicht: Der Strich muss sauber nachgefahren werden'],
      tb('spiel-schreiben','Buchstabe A zum Nachspuren mit grünem Startpunkt'))}
    {row('Erste Wörter schreiben','Zuerst die Namen der Familie, dann Wörter wie Ball, Hund oder Apfel. Hat das Kind ein Wort auf einem Prospekt oder Zettel entdeckt, tippt es die Buchstaben ab, lässt es sich vorlesen und schreibt es nach.',
      ['Namen der ganzen Familie mit Profilbild','Über 20 Wörter mit Bild','Eigene entdeckte Wörter bleiben gespeichert'],
      tb('spiel-woerter','Auswahl der Wörter zum Schreiben mit Bildern und Familiennamen'),True)}
    {row('Rechnen mit Bildern','Äpfel, Autos, Bälle: Das Kind zählt, legt dazu, nimmt weg, vergleicht und verteilt. Die Aufgabe kommt als kleine Geschichte, zum Beispiel „Drei Äpfel. Dazu kommt einer.“',
      ['Zählen, Plus, Minus, gleich viele und Verteilen','Erst bis 5, dann bis 10','Drei Antworten zur Auswahl, groß zum Antippen'],
      tb('spiel-rechnen','Rechenaufgabe 1 plus 1 mit Bildern und drei Antworten'))}
    {row('Die Uhr lernen','Uhr ausprobieren, ablesen oder selbst stellen: Die Zeiger lassen sich mit dem Finger drehen, und die App sagt die Uhrzeit so, wie ihr sie zu Hause sagt.',
      ['Volle Stunde, halb, viertel und dreiviertel','Ablesen und selbst stellen, in mehreren Stufen','Sprechweise der Uhrzeit nach eurer Familie'],
      tb('spiel-uhr','Analoge Uhr mit Zeigern zum Ablesen'),True)}
    {row('Rätsel zum Knobeln','Acht Arten von Rätseln trainieren genaues Hinschauen und Denken: vom Fehler im Bild über Zahlenreihen und Muster bis zu Paaren.',
      ['Fehler im Bild, Was fehlt?, Paare finden','Zahlenreihen, Muster, Einsortieren','Was gehört zusammen? Was passiert als Nächstes?'],
      tb('spiel-raetsel','Rätsel Fehler im Bild mit mehreren gleichen Bildern und einem anderen'))}
    {DEMO}
  </div>
</section>''')

page('listen.html','Listen','Einkaufsliste, eigene Listen, Vorlagen, Essensplan und KiTa-Speiseplan im Familiendashboard, befüllbar am Smartphone, am Küchendisplay und per Alexa.',
 'Unterseite der Familiendashboard-Verkaufsseite zu Listen und Essensplan. Zeigt Einkaufsliste, Packlisten-Vorlagen und den Wochen-Essensplan am Smartphone und am Küchendisplay, mit Bildschirmfotos aus Demodaten.',
 'Listen, die alle füllen können',
 'Die Einkaufsliste, Packlisten und euer Essensplan liegen an einem Ort. Eltern ergänzen sie am Smartphone, alle anderen an der Küchenwand oder per Sprache.',
 ['Einkaufsliste mit Vorschlägen aus euren Einkäufen','Eigene Listen und Vorlagen, z. B. für den Urlaub','Essensplan für Mittag und Abend','KiTa-Speiseplan der Kinder gleich daneben'],
 ph('p-laufweg','Einkaufsliste am Smartphone, sortiert nach Abteilungen: Obst und Gemüse zuerst'),
 f'''<section class="band">
  <div class="wrap">
    {row('Einkaufen ohne Zettel','Wer etwas braucht, schreibt es auf, egal wo: am Smartphone, am Küchendisplay oder per Alexa. Im Laden hakt ihr ab, und alle sehen sofort, was noch fehlt.',
      ['Sortiert nach dem Weg durch euren Supermarkt: Obst zuerst, Tiefkühl zuletzt','„Alexa, sag Familienplaner: Milch auf die Einkaufsliste“','Vorschläge aus euren Kassenbons, was ihr oft kauft','Wünsche der Kinder landen nach eurem Ja direkt hier','Am Küchendisplay per Touch mit Bildschirmtastatur'],
      dp('kueche-einkauf','Küchendisplay mit geöffneter Einkaufsliste und Schnellauswahl'))}
    {row('Eigene Listen und Vorlagen','Für alles, was immer wieder kommt: Packliste Urlaub, Schwimmtasche, Geburtstagsfeier. Aus einer Vorlage wird mit einem Tipp eine neue Liste.',
      ['Beliebig viele Listen mit eigenem Symbol','Einträge nachträglich ändern, Name und Menge','Vorlagen mit einem Tipp wiederverwenden','Neue Listen auch per Alexa anlegen und füllen'],
      ph('p-listen','Listen und Vorlagen am Smartphone'),True)}
    {row('Was gibt es diese Woche?','Der Essensplan zeigt Mittag und Abend für die ganze Woche, am Smartphone und als eigene Ansicht an der Küchenwand. Die Kinder sehen heute und morgen als Bilder.',
      ['Vorschläge aus eurer Rezeptsammlung, die ihr oft kocht','Essenswünsche der Kinder mit einem Ja eingeplant','Per Alexa eintragen und vorlesen lassen'],
      '<div class="duo pic" style="display:grid;gap:16px">'+dp('kueche-essen','Essensplan der Woche am Küchendisplay')+'</div>')}
    {row('Was gibt es heute in der KiTa?','Die App holt den Speiseplan der KiTa oder Schule direkt vom Caterer und zeigt ihn als Woche, je Kind. So gibt es abends nicht zweimal Nudeln. Feiertage und Schließtage stehen gleich mit drin.',
      ['Je Kind ein eigener Speiseplan, auch für verschiedene Einrichtungen','Wochenweise blättern, am Smartphone und an der Küchenwand','Liest den Plan aus der PDF des Caterers, der Aufbau wird für euren Caterer eingerichtet'],
      '<div style="display:grid;gap:16px">'+ph('p-kita','KiTa-Speiseplan der Woche am Smartphone')+dp('kueche-kita','KiTa-Speiseplan am Küchendisplay')+'</div>',True)}
    {DEMO}
  </div>
</section>''')

page('ausgaben.html','Ausgaben','Ausgaben erfassen mit dem Familiendashboard: Kassenzettel fotografieren, Kontoauszug als PDF einlesen, Texterkennung im Browser, Belegarchiv und Steuererklärungs-Ordner.',
 'Unterseite der Familiendashboard-Verkaufsseite zur Ausgabenerfassung. Zeigt Kategorien mit Monatslimit, Kassenzettel-Foto und PDF-Rechnungen mit Texterkennung, das Einlesen von Kontoauszügen als PDF, das Belegarchiv und den Ordner für die Steuererklärung, mit Bildschirmfotos aus Demodaten.',
 'Ausgaben im Blick, Belege im Ordner',
 'Kassenzettel fotografieren, Betrag wird erkannt, fertig. Jeder Beleg landet als PDF in eurem Archiv, und alles für die Steuererklärung liegt schon im richtigen Ordner.',
 ['Kategorien mit Monatslimit und Fortschrittsbalken','Kontoauszug als PDF einlesen, alle Ausgaben auf einmal','Texterkennung direkt im Browser, ohne fremden Dienst','Haken „Steuererklärung“ sortiert den Beleg ein'],
 ph('p-budget','Ausgaben am Smartphone mit Kategorien und Monatslimits'),
 f'''<section class="band">
  <div class="wrap">
    {row('Foto machen, Betrag steht da','Die Kamera öffnet sich direkt in der App. Das Foto wird aufs Blatt zugeschnitten und entschattet, Geschäft, Datum und Betrag werden erkannt und vorgeschlagen. Ihr bestätigt nur noch.',
      ['Auch PDF-Rechnungen bis 20 MB','Ecken des Zuschnitts verschiebbar','Erkennung läuft im Browser, nichts geht an fremde Server','Einträge bleiben nachträglich änderbar'],
      ph('p-ausgaben-steuer','Ausgaben der Kategorie Freizeit mit Steuer-Markierung und PDF-Beleg'))}
    {row('Kontoauszug rein, Monat erfasst','Ladet den Kontoauszug oder die Kreditkartenabrechnung als PDF aus dem Online-Banking und wählt sie in der App aus. Die App fragt bei jeder neuen Ausgabe einzeln: übernehmen, und in welche Kategorie? Ein Nein merkt sie sich für die nächsten Monate.',
      ['Kontoauszüge und Kreditkartenabrechnungen, Datum wird mit ausgelesen','Schon erfasste Ausgaben werden erkannt und nicht doppelt eingetragen','Miete, Versicherungen und Kreditraten bleiben bei den Fixkosten der Budgetplanung','Der Auszug wird nur auf dem Gerät gelesen und nicht gespeichert','Name und Kategorie vor dem Übernehmen änderbar'],
      ph('p-kreditkarte','Eingelesener Auszug: Die App fragt bei jeder Ausgabe, ob sie übernommen wird, mit vorgeschlagener Kategorie'),True)}
    {row('Für wen war das?','Beim Erfassen hakt ihr an, für wen eine Ausgabe war: Winterschuhe für Adrian, Schwimmkurs für Lena. In der Liste steht die Person gleich dabei, und die Budgetplanung zeigt später, wer welche Kosten verursacht.',
      ['Eine, mehrere oder ohne Haken die ganze Familie','Person in jeder Kategorie sichtbar','Auswertung je Person in der Budgetplanung'],
      ph('p-ausgaben-fuer','Formular einer Ausgabe mit Kästchen Für je Person'))}
    {row('Die Steuererklärung sortiert sich selbst','Setzt beim Erfassen den Haken „Steuererklärung“. Der Beleg kommt dann zusätzlich in den Ordner Steuererklärung des Kaufjahres. Im Frühjahr liegt alles beisammen.',
      ['Ordner „Steuererklärung / 2026“ mit Summe aller Belege','Dateinamen wie 2026-12-05_Drogerie_01.pdf','Fotos werden als PDF gespeichert','10 Jahre aufbewahrt, danach automatisch gelöscht'],
      ph('p-belege-steuer','Belegarchiv mit Ordner Steuererklärung 2026, zwei PDF-Belege'),True)}
    {row('Arzt und Apotheke denken an die Steuer','Ausgaben für Arzneimittel und medizinische Leistungen könnt ihr oft bei der Steuer angeben. Deshalb ist der Haken „Steuererklärung“ bei diesen Kategorien schon gesetzt, egal ob ihr von Hand erfasst, einen Beleg fotografiert oder den Kontoauszug einlest.',
      ['Haken bei Arzneimitteln und medizinischen Leistungen vorbelegt','Belege aus der Apotheke werden als Arzneimittel vorgeschlagen','Wer den Haken nicht will, nimmt ihn einfach heraus'],
      ph('p-arznei','Ausgabe Hustensaft in der Kategorie Arzneimittel, Haken Steuererklärung gesetzt'))}
    {row('Auch an der Küchenwand, aber geschützt','Ausgaben und Budget gibt es am Küchendisplay nur nach der Eltern-PIN. Nach zwei Minuten ohne Berührung sperrt sich der Bereich von selbst.',
      ['Eltern-PIN an der Küche, am Smartphone Fingerabdruck oder Face ID','Kinder sehen keine Beträge','Mit eigenem Server zu Hause sichern sich die Belege nachts dorthin'],
      dp('kueche-woche','Küchendisplay'),True)}
    {DEMO}
  </div>
</section>''')

page('budgetplanung.html','Budgetplanung','Budgetplanung im Familiendashboard: Grafiken zu Einnahmen, Ausgaben, Fixkosten und Krediten, Steuererklärung vorbereiten, Gesundheitskosten mit Erstattungen, Gehaltsnachweise per Mail auslesen, Jahresabschluss als Excel.',
 'Unterseite der Familiendashboard-Verkaufsseite zur Budgetplanung. Zeigt die Vorbereitung der Steuererklärung, Gesundheitskosten mit Erstattungen, Grafiken zu Einnahmen und Ausgaben je Monat, aufsummiertem Saldo, Fixkosten-Hochrechnung, Kostenarten und Restschuld aller Kredite sowie Verdienstnachweise, die per Mail, PDF oder Foto ausgelesen werden. Alle Zahlen sind Demodaten.',
 'Das ganze Familienbudget in Grafiken',
 'Die Budgetplanung rechnet aus euren Einnahmen, Fixkosten, Krediten und erfassten Ausgaben, wo ihr steht und wohin es geht. Jeden Monat, jedes Jahr und fünf Jahre voraus. Dazu bereitet sie eure Steuererklärung vor und behält Arztrechnungen und Erstattungen im Blick.',
 ['Monat, Jahr, Analysen, Fixkosten, Einnahmen, Schulden, Gesundheit, Steuererklärung','<a href="#steuer">Steuererklärung vorbereiten</a>: alles je Person, als Liste fürs Steuerprogramm','<a href="#gesundheit">Gesundheitskosten</a>: Erstattungen je Person und ob sich Einreichen lohnt','Gehaltsnachweise per Mail, PDF oder Foto auslesen','Monats- und Jahresabschluss als Excel'],
 vid('eltern','ph','Video: Eltern-App am Smartphone mit Kalender, Wünschen, Listen, Ausgaben und Budgetplanung'),
 f'''<section class="band" id="steuer">
  <div class="wrap">
    <h2>Die Steuererklärung bereitet sich übers Jahr selbst vor</h2>
    <p class="lead">Im Reiter „Steuererklärung“ landet alles, was ihr im Jahr mit dem Haken „Steuererklärung“ versehen habt: Ausgaben, Fixkosten und Termine, je Person. Im Februar müsst ihr nichts mehr zusammensuchen, sondern nur noch übertragen.</p>
    {row('Eine Liste, Zeile für Zeile zum Übertragen','Die App sortiert alles in der Reihenfolge, in der ein übliches Steuerprogramm danach fragt: über euch, euren Job, eure Ausgaben. Wert antippen kopiert ihn, danach abhaken. So seht ihr jederzeit, was schon drin ist.',
      ['Je Person, gemeinsam oder getrennt veranlagt','„Vorher noch klären“ nennt, was noch fehlt','Werbungskosten, Sonderausgaben und außergewöhnliche Belastungen getrennt','Eigenes Blatt im Jahresabschluss und ein Steuerordner mit allen Belegen'],
      ph('p-steuer','Liste zum Übertragen ins Steuerprogramm mit Abschnitten Über dich, Job und Ausgaben, darunter Werbungskosten und geschätzte Rückerstattung'))}
    {row('Bürotage, Dienstreisen und Lohnsteuer','Die Bürotage zählt die App aus dem Kalender: Arbeitstage ohne Feiertage, Urlaub, Krankheit und Homeoffice. Dienstreisen tragt ihr mit Ziel und Kilometern ein. Die Lohnsteuerbescheinigung lest ihr per PDF, Foto oder Mail ein.',
      ['Homeoffice per Antippen im Kalender','Fahrten ins Büro mit eurer Entfernung','Dienstreisen mit Verpflegung, auch teilweise erstattet','Einzelne Werbungskosten und Sonderausgaben von Hand'],
      ph('p-steuer-tage','Werbungskosten von Kathrin mit Arbeitstagen, Urlaub, Krankheit, Bürotagen und Knopf Dienstreise'),True)}
    {row('Wie viel ungefähr zurückkommt','Eine Simulation schätzt aus Gehalt, Steuerklasse und euren Abzügen, was ihr ungefähr zurückbekommt. Fürs laufende Jahr rechnet sie hoch und wird mit jedem Verdienstnachweis genauer. Ihr seht auch, ob getrennte Veranlagung günstiger wäre.',
      ['Steuerklassen und Veranlagung zum Ausprobieren','Hochrechnung aus den Verdienstnachweisen','Vergleich gemeinsam oder getrennt','Grafik je Person in den Analysen'],
      ph('p-steuer-sim','Steuer-Simulation mit Veranlagung, Steuerklassen, Lohnsteuer je Elternteil und geschätzter Rückerstattung'))}
    <figure class="wide-chart">{chart('bp-steuer','Säulengrafik mögliche Werbungskosten, Sonderausgaben und außergewöhnliche Belastungen je Elternteil',1100,542)}</figure>
  </div>
</section>
<section class="band alt" id="gesundheit">
  <div class="wrap">
    <h2>Arztrechnungen und Erstattungen im Griff</h2>
    <p class="lead">Der Reiter „Gesundheit“ sammelt alle Arzt- und Apothekenrechnungen aus den Ausgaben, je Person. Ihr seht, was eingereicht ist, was erstattet wurde und was ihr selbst getragen habt.</p>
    {row('Was erstattet ist und was noch offen','Zu jeder Rechnung haltet ihr fest, ob sie eingereicht ist und wie viel zurückkam. Die Grafik zeigt je Person, was erstattet, was noch offen und was selbst getragen ist.',
      ['Arztrechnung als PDF oder Foto: Die App schlägt Datum und Beträge vor, ihr prüft sie','Art der Rechnung: Behandlung, Rezept, Zahnersatz, Vorsorge','Haken „auf Rezept“, Arzneimittel ohne Rezept eigens ausgewiesen','Geschätzte Summe, was voraussichtlich noch zurückkommt'],
      ph('p-gesundheit','Reiter Gesundheit mit Summen für Rechnungen, Erstattet, Eingereicht und Selbst getragen und Grafik je Person'),True)}
    {row('Einreichen oder lieber sammeln?','Wer einen Tarif mit Beitragsrückerstattung hat, steht jedes Jahr vor der Frage: Rechnungen einreichen oder die Rückerstattung mitnehmen? Die App vergleicht beides je Person, auch nach Steuer, und sagt, ab welchem Betrag sich das Einreichen lohnt.',
      ['Empfehlung je Person, mit Begründung','Auch gesetzlich versichert mit Zusatzversicherungen','Jährliche Vertragsinformation einlesen','Die Regeln eurer Versicherungen richten wir für euch ein'],
      ph('p-gesundheit-rat','Empfehlung für Lena: noch nicht einreichen, die Rückerstattung bringt mehr als das Einreichen'))}
    {row('Bereit für die Steuererklärung','Für die Steuer zählt nur, was ihr selbst getragen habt. Die App zieht Erstattungen ab, zeigt den zumutbaren Eigenanteil und schätzt, ob sich die Kosten überhaupt auswirken. Alles landet automatisch im Reiter „Steuererklärung“.',
      ['Erstattungen werden abgezogen','Zumutbarer Eigenanteil grob geschätzt','Arzneimittel ohne Rezept werden nicht mitgezählt'],
      ph('p-gesundheit-steuer','Prüfung für die Steuererklärung mit selbst getragenen Gesundheitskosten und zumutbarem Eigenanteil'),True)}
    <p class="demo">Die Steuer- und Erstattungswerte sind Schätzungen zur eigenen Orientierung. Sie ersetzen keine Steuer- oder Versicherungsberatung, und es gibt keine Gewähr für Beträge. Die Regeln eurer Tarife stellen wir mit euch zusammen ein.</p>
  </div>
</section>
<section class="band">
  <div class="wrap">
    <h2>Grafiken, die sofort zeigen, wo ihr steht</h2>
    <p class="lead">Jede Grafik lässt sich antippen und auf Wunsch als Tabelle aufklappen. Alles passt aufs Smartphone, ohne seitliches Scrollen.</p>
    <div class="charts">
      <figure>{chart('bp-ein-aus','Säulengrafik Einnahmen und Ausgaben je Monat',1100,449)}<figcaption><b>Einnahmen und Ausgaben je Monat</b>Zwölf Monate nebeneinander, Ausreißer wie Urlaubsgeld oder Weihnachten erkennt ihr sofort.</figcaption></figure>
      <figure>{chart('bp-fixtrend','Liniengrafik Entwicklung der Fixkosten mit gestrichelter Hochrechnung',1100,509)}<figcaption><b>Entwicklung der Fixkosten</b>Seit Start der App bis heute, danach gestrichelt hochgerechnet: Kredite laufen aus, Verträge ändern sich, ihr seht, wann es leichter wird.</figcaption></figure>
      <figure>{chart('bp-saldo','Liniengrafik Saldo seit Jahresbeginn',1100,416)}<figcaption><b>Saldo seit Jahresbeginn</b>Wie viel bisher übrig geblieben ist, aufsummiert Monat für Monat.</figcaption></figure>
      <figure>{chart('bp-restschuld','Flächengrafik Restschuld aller Kredite',1100,416)}<figcaption><b>Restschuld aller Kredite</b>Von der Auszahlung bis zur letzten Rate, mit Markierung für heute.</figcaption></figure>
      <figure>{chart('bp-personen','Grafik Wer hat welche Ausgaben, Beträge je Person',1100,509)}<figcaption><b>Wer hat welche Ausgaben?</b>Was im Jahr auf Kathrin, Herbert, Lena und Adrian entfällt, aus den Haken „Für“ bei den Ausgaben und eurem Plan.</figcaption></figure>
      <figure>{chart('bp-einkommen','Grafik Kosten im Verhältnis zum Einkommen je Person',1100,509)}<figcaption><b>Kosten im Verhältnis zum Einkommen</b>Was jede Person kostet, neben dem, was sie einbringt. Bei Kindern zählt zum Beispiel das Kindergeld.</figcaption></figure>
      <figure class="wide">{chart('bp-kostenarten','Balkengrafik Kostenarten im Jahr',1100,425)}<figcaption><b>Kostenarten im Jahr</b>Wohnen, Versicherung, Auto, Konsum: welcher Bereich wie viel vom Jahr ausmacht.</figcaption></figure>
    </div>
  </div>
</section>
<section class="band alt">
  <div class="wrap">
    {row('Der Monat auf einen Blick','Einnahmen, Ausgaben, Saldo, Sparquote, Kreditquote und Restschuld stehen ganz oben. Darunter seht ihr für jede Person, was sie einbringt und was auf sie entfällt.',
      ['Erfasste Ausgaben fließen automatisch ein','Fixkosten monatlich, vierteljährlich oder jährlich mit Abbuchungsmonat','Betragsänderungen mit „wirksam ab“','Ausblick fünf Jahre mit Gehaltssimulation','Monatsabschluss als Excel, der Jahresabschluss erst, wenn ihr ihn freigebt'],
      ph('p-bp-monat','Monatsübersicht der Budgetplanung mit Kennzahlen und Tabelle je Person'))}
    {row('Schulden und Kredite unter Kontrolle','Für jeden Kredit seht ihr Restschuld, schon Getilgtes, Zinsen pro Tag und das Datum, an dem ihr schuldenfrei seid. Sondertilgungen rechnet die App gleich mit ein.',
      ['Raten erscheinen automatisch in den Fixkosten','Laufzeiten aller Kredite als Balken','Hinweis, ab wann im Monat mehr frei ist'],
      ph('p-bp-kredite','Kredit-Übersicht mit Restschuld, Zinsen pro Tag und Schuldenfrei-Datum'),True)}
  </div>
</section>
<section class="band">
  <div class="wrap">
    {row('Gehaltsnachweise lesen sich selbst','Leitet eure Verdienstnachweise einfach per Mail an euer eigenes Lohn-Postfach weiter. Die App holt sie ab, liest Brutto, Netto und Monat aus und trägt das Gehalt in die Planung ein.',
      ['Per Mail, als PDF hochladen oder Ausdruck fotografieren','Nur Mails von freigegebenen Absendern werden übernommen','Ablage als PDF je Person und Jahr auf eurem Server','Auslesen im Browser, kein fremder Dienst'],
      chart('bp-verdienst','Kasten Verdienstnachweise mit Knöpfen PDF hochladen und Ausdruck fotografieren',1100,591))}
    {DEMO}
  </div>
</section>
</section>''')

page('copilot.html','Copilot','Der Copilot im Familiendashboard: Fragen zu Kalender, Budget, Schulden, Steuer und Gesundheit in eigenen Worten stellen, Einträge vorbereiten lassen und bestätigen. Für Kinder eine eng begrenzte Fassung zum Sprechen.',
 'Unterseite der Familiendashboard-Verkaufsseite zum KI-Copilot. Zeigt, wie Eltern Fragen zu ihren eigenen Daten stellen (Schulden, Budget, Ausgaben, Termine, Steuer, Gesundheit), Einträge als Karte zum Bestätigen vorbereiten lassen, Kassenzettel und Verdienstnachweise anhängen und diktieren. Dazu die eng begrenzte Kinder-Fassung zum Sprechen (Kalender vorlesen, Wünsche vorbereiten) als behutsamer erster Kontakt mit KI, sowie Kosten und Datenschutz: eigener KI-Zugang beim KI-Anbieter, Abrechnung nach Verbrauch. Alle Bilder mit Demodaten.',
 'Fragt eure App einfach',
 'Der Copilot beantwortet Fragen zu euren eigenen Daten in ganz normalen Sätzen und bereitet Einträge für euch vor. Die Zahlen rechnet die App selbst, die KI formuliert nur die Antwort. Gespeichert wird erst, wenn ihr auf „Speichern“ tippt.',
 ['Fragen zu Schulden, Budget, Ausgaben, Terminen, Steuer und Gesundheit','Einträge vorbereiten: Fixkosten, Termine, Einkaufsliste, Gehalt und mehr','Kassenzettel, Rechnung oder Verdienstnachweis fotografieren oder als PDF anhängen','Diktieren statt tippen','<a href="#kinder">Für Kinder</a>: eng begrenzt zum Sprechen, ein behutsamer erster Kontakt mit KI','<a href="#kosten">Optional</a>: braucht einen eigenen KI-Zugang, der separat bezahlt wird'],
 vid('copilot','ph','Video: Copilot am Eltern-Smartphone beantwortet eine Frage zu den Schulden, liest einen Kassenzettel und setzt Einträge auf die Einkaufsliste'),
 f'''<section class="band">
  <div class="wrap">
    <h2>Fragen an eure eigenen Daten</h2>
    <p class="lead">Ihr müsst nicht mehr wissen, in welchem Reiter etwas steht. Fragt einfach, wie ihr eine Freundin fragen würdet. Der Copilot sieht in der App nach und sagt euch, woher die Zahlen kommen.</p>
    {row('Wo stehen wir in einem Jahr?','„Wie hoch ist der Schuldenstand aller Kredite zum 01.01.2028?“ Der Copilot holt die Restschuld aus dem Tilgungsplan der App, je Kredit und als Summe, mit dem Datum, an dem ihr schuldenfrei seid.',
      ['Restschuld zu jedem Stichtag, auch in der Zukunft','Budgetplanung je Monat: Einnahmen, Ausgaben, was übrig bleibt','Wofür ihr diesen Monat am meisten ausgegeben habt','Fixkosten, Gehälter und Einkäufe laut Kassenbons'],
      ph('p-copilot','Copilot-Antwort: Schuldenstand aller Kredite zum 01.01.2028 je Kredit und als Summe'))}
    {row('Steuer, Gesundheit und Termine auf Nachfrage','„Was bekommen wir bei der Steuererklärung ungefähr zurück?“ oder „Welche Arztrechnungen haben wir noch nicht eingereicht?“ Die Antwort kommt aus den Reitern Steuererklärung und Gesundheit, mit dem Hinweis, dass es Schätzwerte sind.',
      ['Geschätzte Rückerstattung und was noch offen ist','Arztrechnungen und Erstattungen je Person','Was nächste Woche ansteht und was es zu essen gibt','Unter jeder Antwort steht, aus welchem Bereich die Daten stammen'],
      ph('p-copilot-steuer','Copilot-Antwort: geschätzte Rückerstattung der Steuererklärung mit Werbungskosten und außergewöhnlichen Belastungen'),True)}
  </div>
</section>
<section class="band alt">
  <div class="wrap">
    <h2>Er bereitet vor, ihr entscheidet</h2>
    <p class="lead">Aufträge wie „Trage ab Februar Musikschule für Lena mit 38 € im Monat ein“ werden zu einer Karte. Die App prüft die Angaben, zeigt, was sie selbst angenommen hat, und speichert erst nach eurem Tipp auf „Speichern“. Löschen kann der Copilot nichts.</p>
    {row('Eine Karte zum Prüfen','Ihr seht genau, was eingetragen würde. Passt etwas nicht, verwerft ihr die Karte oder sagt einfach, was anders sein soll.',
      ['Fixkosten und feste Einnahmen anlegen oder ändern','Kredite, Kreditkarten und Dispo: Rate, Zins, Sondertilgung, Rückzahlung','Gehalt je Monat, Sondereinnahmen, Ausgaben','Erstattung einer Arztrechnung','Termine anlegen und verschieben, Einkaufsliste, Essensplan'],
      ph('p-copilot-karte','Karte „Neue Fixkosten-Position“ Musikschule Lena mit Knöpfen Verwerfen und Speichern'))}
    {row('Kassenzettel und Unterlagen einfach anhängen','Fotografiert einen Kassenzettel oder hängt eine PDF an, auch ohne ein Wort dazu. Aus dem Kassenzettel wird eine Ausgabe, aus dem Verdienstnachweis ein Gehalt, aus dem Schreiben der Versicherung eine Erstattung, aus der Einladung ein Termin. Beim Speichern legt die App das Foto oder die PDF als Beleg ab.',
      ['📷 Foto oder 📎 Foto und PDF anhängen','🎤 Diktieren statt tippen','Bei Wichtigem trotzdem im jeweiligen Bereich nachsehen: Auch eine KI kann sich irren'],
      ph('p-copilot-beleg','Karte „Neue Ausgabe“ aus einem fotografierten Kassenzettel der Bäckerei mit Betrag, Kategorie und Beleg'),True)}
    {row('Sogar Einstellungen','„Stell bei Herbert den Kalender auf die Wochenansicht“: Der Copilot ändert die Grundansicht des Kalenders und hell oder dunkel, für euch selbst oder das andere Elternteil. Dazu die PIN am Küchendisplay bei Wünschen und den Copilot der Kinder.',
      ['Gilt auf allen Geräten der Person, sobald die App dort geöffnet wird','Danach lässt sich alles wie gewohnt selbst umstellen','PIN, Passwort und das Kostenlimit ändert der Copilot nicht'],
      ph('p-copilot-einstellung','Karte „Einstellung ändern“: Grundansicht des Kalenders für Herbert auf Woche'))}
  </div>
</section>
<section class="band" id="kinder">
  <div class="wrap">
    <h2>Der erste Umgang mit KI, behutsam begleitet</h2>
    <p class="lead">Am Kinder-Tablet gibt es eine eigene, stark eingeschränkte Fassung zum Sprechen. So lernen die Kinder ganz nebenbei, wie man mit einer KI umgeht: deutlich fragen, zuhören, nachfragen, wenn sie etwas nicht verstanden hat. Und dass am Ende Mama und Papa entscheiden.</p>
    {row('Sprechen statt lesen','Das Kind tippt auf das Mikrofon und fragt zum Beispiel „Wann ist wieder Schwimmkurs?“. Die Antwort wird vorgelesen und mit einem großen Bild gezeigt. Lesen muss das Kind dafür nicht können.',
      ['Liest nur den eigenen Kalender des Kindes vor, ohne Ort und Notizen','Sagt ehrlich, dass sie ein Computer-Programm ist und kein Mensch','Bei allem anderen verweist sie freundlich an Mama oder Papa'],
      tb('kind-copilot-kalender','Kinder-Tablet: Antwort mit großem Schwimmbild „Dein Schwimmkurs ist heute, um vier Uhr am Nachmittag“'),True)}
    {row('Wünsche in eigenen Worten','Kinder dürfen sich alles wünschen, auch ein Pferd. Die KI bereitet den Wunsch vor, das Kind schickt ihn selbst mit dem grünen Haken ab. Ob er in Erfüllung geht, entscheiden die Eltern, die KI verspricht nichts.',
      ['Einkauf, Unternehmung und Essen wie bei den Bildkacheln','Großes wird zum „Herzenswunsch“, den ihr mit Ja oder Nein beantwortet','Eltern bekommen wie gewohnt eine Mitteilung'],
      tb('kind-copilot','Kinder-Tablet: „Du wünschst dir: ein Pferd. Soll ich das abschicken?“ mit Knöpfen Nein und Ja'))}
    {row('Ihr behaltet den Überblick','In den Einstellungen schaltet ihr den Copilot für die Kinder ein und aus und lest nach, was sie gefragt haben und was geantwortet wurde.',
      ['Nur Kalender und Wünsche, keine Fotos, keine Dateien, kein Zugriff auf eure übrigen Daten. Das ist technisch getrennt, nicht nur eine Bitte an die KI','Eigene Regeln für Kinder: kurz, freundlich, nichts Gruseliges, keine Fragen nach Persönlichem','Fragen und Antworten der letzten 7 Tage zum Nachlesen','Höchstens 40 Fragen je Kind und Tag'],
      ph('p-copilot-kinder','Einstellungen: Schalter „In der Kinder-Ansicht“ und die Fragen der letzten 7 Tage mit Antworten'),True)}
    <p class="demo">Der Copilot für Kinder ist für die Nutzung zu Hause gedacht, mit euch als Eltern in der Nähe. Er ersetzt keine Aufsicht und keine Erklärung von euch, und wie jede KI kann er sich irren oder etwas falsch verstehen.</p>
  </div>
</section>
<section class="band alt" id="kosten">
  <div class="wrap">
    {row('Kosten und Datenschutz, offen gesagt','Der Copilot ist optional. Er braucht einen eigenen Zugang beim KI-Anbieter Anthropic (Claude). Diesen Zugang erwerbt und bezahlt ihr separat direkt beim Anbieter, er ist in keinem unserer Preise enthalten. Abgerechnet wird nach Verbrauch in US-Dollar. Wir helfen euch beim Einrichten.',
      ['Monatslimit in der App, voreingestellt 10 US-$ für beide Eltern zusammen','Der Verbrauch des Monats steht jederzeit in der App','Eure Frage, angehängte Fotos und PDFs und die Daten, die für die Antwort nötig sind, gehen an den KI-Anbieter in den USA, auch Finanz- und Gesundheitsdaten','Beim Diktieren wandelt der Browser die Sprache in Text um, in Chrome über Google','Gespräche löscht die App einen Tag nach der letzten Frage; abgelegte Belege bleiben','Ohne KI-Zugang ist der Copilot einfach ausgeblendet, alles andere funktioniert wie gewohnt'],
      ph('p-copilot-kosten','Kasten „Kosten und Datenschutz“ mit Verbrauch des Monats, Monatslimit und Hinweisen zur Datenübertragung'))}
    <p class="demo">In der <a href="demo.html">Demo</a> antwortet keine echte KI: Dort zeigen vorbereitete Beispielantworten mit den erfundenen Demodaten, wie der Copilot arbeitet. Alle Bilder und Videos zeigen Demodaten.</p>
  </div>
</section>''')

# ---------- Weitere Softwarelösungen ----------
PRODUKTE_JS='''<script>
{
const $=id=>document.getElementById(id);
const show=(cls,html)=>{$('k-msg').className='msg '+cls;$('k-msg').innerHTML=html};
$('kontakt').addEventListener('submit',async ev=>{
  ev.preventDefault();
  const f=ev.target;
  if(!$('k-name').value.trim()){show('err','Bitte geben Sie Ihren Namen an.');$('k-name').focus();return}
  if(!/^[^@\\s]+@[^@\\s]+\\.[^@\\s]+$/.test($('k-mail').value.trim())){show('err','Bitte geben Sie eine gültige E-Mail-Adresse an.');$('k-mail').focus();return}
  if(!$('k-text').value.trim()){show('err','Bitte beschreiben Sie kurz, welche App Sie sich wünschen.');$('k-text').focus();return}
  if(!$('k-ds').checked){show('err','Bitte stimmen Sie der Verarbeitung Ihrer Angaben zu.');$('k-ds').focus();return}
  $('k-send').disabled=true;show('','Wird gesendet …');
  try{
    const r=await fetch(f.action,{method:'POST',body:new FormData(f),headers:{'Accept':'application/json'}});
    const j=await r.json();
    if(!r.ok||!j.ok)throw new Error(j.fehler||'Fehler');
    show('ok','<b>Danke für Ihre Anfrage!</b> Wir melden uns in den nächsten Tagen per E-Mail.');
    f.reset();
  }catch(e){
    show('err','Die Anfrage konnte gerade nicht gesendet werden. Bitte versuchen Sie es später noch einmal oder schreiben Sie an <a href="mailto:kontakt@appwerkstatt.info">kontakt@appwerkstatt.info</a>.');
  }finally{$('k-send').disabled=false}
});
}
</script>'''
def produkt(icon,h,p,items):
    return f'<article class="prod"><span class="prod-ic" aria-hidden="true">{icon}</span><h3>{h}</h3><p>{p}</p>{checks(items)}</article>'
html=f'''<!DOCTYPE html>
<html lang="de">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Weitere Softwarelösungen · Appwerkstatt</title>
{APPW_ICON}
<meta name="claude:search" content="Unterseite der Familiendashboard-Verkaufsseite: individuelle Apps auf Anfrage, zum Beispiel für die Unternehmensführung oder die Showroom-Organisation im Einzelhandel, mit Kontaktformular für die eigene Anfrage.">
<meta name="description" content="Individuelle Apps auf Anfrage: maßgeschneidert für Unternehmen, Showrooms und Teams, entwickelt vom Team hinter dem Familiendashboard. Jetzt unverbindlich anfragen.">
<link href="fonts/poppins.css" rel="stylesheet">
<link href="css/site.css" rel="stylesheet">
</head>
<body>
{header('produkte.html', tabs_on=False, brand=('produkte.html','Appwerkstatt'))}
<main>
<section class="band sub-hero">
  <div class="wrap">
    <div>
      <h1>Eure eigene App, auf Anfrage entwickelt</h1>
      <p class="lead">Das Familiendashboard ist nur ein Beispiel. Nach dem gleichen Prinzip entwickeln wir auf Anfrage auch andere Apps, individuell für Ihr Unternehmen, Ihr Team oder Ihre Idee. Sie beschreiben, was Sie brauchen, wir machen daraus eine App, die genau dazu passt.</p>
      {checks(['Individuell entwickelt, nicht von der Stange','Läuft im Browser auf Smartphone, Tablet, PC und Wanddisplay','Ihre Daten bleiben auf Ihrem eigenen Server oder Webspace'])}
      <div class="cta" style="display:flex;flex-wrap:wrap;gap:12px;margin-top:26px"><a class="btn" href="#anfrage-produkt">Unverbindlich anfragen</a></div>
    </div>
  </div>
</section>
<section class="band alt">
  <div class="wrap">
    <h2>Zum Beispiel</h2>
    <div class="prods">
      {produkt('📈','Unternehmensführung','Ein Cockpit für Ihr Unternehmen: wichtige Kennzahlen, Aufgaben und Termine auf einen Blick, für die Geschäftsführung und das Team.',['Kennzahlen und Auswertungen als Grafiken','Aufgaben, Zuständigkeiten und Fristen','Urlaubs- und Einsatzplanung','Rollen und Rechte für Geschäftsführer, Team und Buchhaltung'])}
      {produkt('🛋️','Showroom-Organisation','Zum Beispiel im Einzelhandel: Ihr Showroom wird digital und vernetzt. Alles läuft in einer App zusammen, von der Organisation im Hintergrund bis zu den Bildschirmen, die Ihre Kunden sehen.',['Digitalisierung und Vernetzung: Ausstellungsstücke, Termine und Aufgaben an einem Ort, auf allen Geräten aktuell','Unterhaltung für Kunden: Produktinfos, Angebote und Inspiration zum Antippen','Unterhaltung für Kinder: eine eigene Spiel- und Malecke auf dem Tablet, damit die Eltern in Ruhe beraten werden','Anzeigen gestalten: Inhalte für die Displays im Showroom selbst zusammenstellen und zentral steuern','Smarte Licht- und Musiksteuerung: Beleuchtung und Hintergrundmusik im Showroom per App oder nach Zeitplan steuern'])}
      {produkt('💡','Ihre eigene Idee','Ein Verein, eine Praxis, ein Handwerksbetrieb oder ein ganz anderes Vorhaben? Erzählen Sie uns davon, wir prüfen gemeinsam, was möglich ist.',['Kostenlose Erstberatung','Festpreis-Angebot nach dem Gespräch','Auf Wunsch mit passender Hardware und Wartung'])}
    </div>
  </div>
</section>
<section class="band">
  <div class="wrap">
    <h2>Außerdem von der Appwerkstatt</h2>
    <div class="prods">
      <a class="prod prod-link" href="3d-druck.html"><span class="prod-ic" aria-hidden="true">🖨️</span><h3>3D-Druck</h3><p>Ihre Modelle in PLA oder PETG, bis zu vierfarbig. STL-Datei öffnen, Gewicht und Richtpreis sofort sehen.</p></a>
      <a class="prod prod-link" href="ortung.html"><span class="prod-ic" aria-hidden="true">📍</span><h3>Tag-Halsketten für Kinder</h3><p>Ortung der Kinder auf Weihnachtsmarkt, Volksfest und anderen Großveranstaltungen. In Kürze verfügbar.</p></a>
    </div>
  </div>
</section>
<section class="band" id="anfrage-produkt">
  <div class="wrap narrow">
    <h2>Ihre individuelle Anfrage</h2>
    <p class="lead">Beschreiben Sie kurz, welche App Sie sich wünschen. Wir melden uns per E-Mail und besprechen die Einzelheiten. Die Anfrage ist unverbindlich.</p>
    <form id="kontakt" class="card-form" action="kontakt.php" method="post" novalidate>
      <div class="two">
        <label>Name<input type="text" id="k-name" name="name" autocomplete="name" required></label>
        <label>E-Mail<input type="email" id="k-mail" name="email" autocomplete="email" required></label>
      </div>
      <div class="two">
        <label>Firma oder Organisation (optional)<input type="text" id="k-firma" name="firma" autocomplete="organization"></label>
        <label>Telefon (optional)<input type="tel" id="k-tel" name="telefon" autocomplete="tel"></label>
      </div>
      <label>Ihre Anfrage<textarea id="k-text" name="nachricht" required placeholder="Zum Beispiel: Wir haben drei Showrooms und möchten Ausstellungsstücke und Beratungstermine an einem Ort verwalten."></textarea></label>
      <label class="hp" aria-hidden="true">Bitte leer lassen<input type="text" name="website" tabindex="-1" autocomplete="off"></label>
      <label class="check"><input type="checkbox" id="k-ds" name="datenschutz" required><span>Ich bin einverstanden, dass meine Angaben zur Bearbeitung der Anfrage verwendet werden. Mehr in der <a href="datenschutz.html">Datenschutzerklärung</a>.</span></label>
      <button class="btn" type="submit" id="k-send">Anfrage senden</button>
      <div id="k-msg" role="status"></div>
    </form>
  </div>
</section>
</main>
{FOOTER.replace('© 2026 Familiendashboard','© 2026 Appwerkstatt')}
{VIDJS}
{PRODUKTE_JS}
</body>
</html>
'''
open('produkte.html','w').write(html)

# ---------- Appwerkstatt: Ortungs-Halsketten und 3D-Druck ----------
APPW_FOOTER=FOOTER.replace('© 2026 Familiendashboard','© 2026 Appwerkstatt')

DEMO_JS='''<script>
{
const MODES={eltern:{w:390,h:844,cls:'ph',pad:16},kind:{w:768,h:1024,cls:'tb',pad:24},kueche:{w:1024,h:600,cls:'dp',pad:24}};
const stage=document.getElementById('demo-stage'),dev=document.getElementById('demo-dev'),frame=document.getElementById('demo-frame'),voll=document.getElementById('demo-voll');
let mode='eltern';
const fit=()=>{const m=MODES[mode];const maxW=stage.clientWidth-m.pad;const maxH=Math.max(440,innerHeight*0.88)-m.pad;
  const s=Math.min(1,maxW/m.w,mode==='kueche'?1:maxH/m.h);
  frame.style.width=m.w+'px';frame.style.height=m.h+'px';frame.style.transform='scale('+s+')';
  dev.style.width=(m.w*s+m.pad)+'px';dev.style.height=(m.h*s+m.pad)+'px';dev.className='dev demo-dev '+m.cls;};
const show=(m)=>{mode=m;for(const b of document.querySelectorAll('[data-rolle]'))b.setAttribute('aria-pressed',String(b.dataset.rolle===m));
  for(const t of document.querySelectorAll('[data-tipps]'))t.hidden=t.dataset.tipps!==m;
  document.querySelector('.demo-grid').classList.toggle('breit',m==='kueche');
  const url='demo/app/?rolle='+m;frame.src=url;voll.href=url;fit();};
for(const b of document.querySelectorAll('[data-rolle]'))b.addEventListener('click',()=>show(b.dataset.rolle));
document.getElementById('demo-neu').addEventListener('click',()=>show(mode));
new ResizeObserver(fit).observe(stage);addEventListener('resize',fit);
const start=new URLSearchParams(location.search).get('rolle');show(MODES[start]?start:'eltern');
}
</script>'''
def demo_page():
    tips=lambda key,items:f'<ul class="checks demo-tipps" data-tipps="{key}"{" hidden" if key!="eltern" else ""}>'+''.join(f'<li>{i}</li>' for i in items)+'</ul>'
    html=f'''<!DOCTYPE html>
<html lang="de">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Demo zum Ausprobieren · Familiendashboard</title>
{APPW_ICON}
<meta name="claude:search" content="Unterseite der Familiendashboard-Verkaufsseite mit einer klickbaren Demo der App im Browser: Eltern am Smartphone, Kinder am Tablet und Küchendisplay, mit einer erfundenen Familie und Demodaten, die nur im Browser bleiben.">
<meta name="description" content="Das Familiendashboard direkt im Browser ausprobieren: Eltern-App, Kinder-Ansicht und Küchendisplay mit einer erfundenen Beispielfamilie.">
<link href="fonts/poppins.css" rel="stylesheet">
<link href="css/site.css" rel="stylesheet">
</head>
<body>
{header('demo.html')}
<main>
<section class="band sub-hero demo-hero">
  <div class="wrap">
    <div>
      <h1>Probiert die App einfach aus</h1>
      <p class="lead">Hier läuft das Familiendashboard direkt im Browser, mit einer erfundenen Familie: Kathrin und Herbert mit ihren Kindern Lena und Adrian. Tippt euch durch Kalender, Listen, Wünsche, Ausgaben, den Copilot und die Lernspiele, tragt etwas ein und nehmt Wünsche an. Alles bleibt nur in eurem Browser und ist nach dem Neuladen wieder weg.</p>
    </div>
  </div>
</section>
<section class="band alt demo-band" id="demo">
  <div class="wrap">
    <div class="demo-rollen" role="group" aria-label="Ansicht wählen">
      <button type="button" class="btn sec" data-rolle="eltern" aria-pressed="true">📱 Eltern am Smartphone</button>
      <button type="button" class="btn sec" data-rolle="kind" aria-pressed="false">🧒 Kinder am Tablet</button>
      <button type="button" class="btn sec" data-rolle="kueche" aria-pressed="false">🍳 Küchendisplay</button>
    </div>
    <div class="demo-grid">
      <div class="demo-stage" id="demo-stage">
        <div class="dev demo-dev ph" id="demo-dev"><iframe id="demo-frame" title="Klickbare Demo des Familiendashboards"></iframe></div>
      </div>
      <aside class="demo-info">
        <h2>Das könnt ihr ausprobieren</h2>
        {tips('eltern',['Oben rechts das Menü öffnen und zwischen Kalender, Essen, KiTa-Speiseplan, Listen, Wünschen, Ausgaben und Budgetplanung wechseln','Bei „KiTa-Speiseplan“ sehen, was Lena und Adrian diese Woche in der KiTa essen, und bei „Essen“ die Vorschläge aus der Rezeptsammlung ansehen','Bei „Wünsche“ Lenas Wünsche annehmen: Erdbeeren landen auf der Einkaufsliste, Pfannkuchen im Essensplan','Oben links auf „Liste ▾“ tippen und eine von neun Kalenderansichten wählen. Der Stern macht sie zur Standardansicht','Den Skiurlaub antippen: ein Termin über vier Tage mit Von und Bis','Einen Termin oder Geburtstag anlegen, das Datum in der Monatsansicht wählen und einen Termin antippen, um „Mitnehmen“ oder „Abholen“ zu ergänzen','Eine Ausgabe erfassen, bei „Für“ ein Kind anhaken und im Monat ansehen, wie viel vom Limit noch übrig ist','Bei „Listen“ die Einkaufsliste öffnen: Sie ist nach dem Weg durch den Supermarkt sortiert. Mit ✏️ ändert ihr einen Eintrag','In der Budgetplanung unter „Analysen“ sehen, wer welche Ausgaben hat','Unter „Steuererklärung“ liegt alles mit dem Haken bereit, samt Liste zum Übertragen ins Steuerprogramm und geschätzter Rückerstattung','Unter „Gesundheit“ Arztrechnungen und Erstattungen je Person ansehen und, ob sich Einreichen lohnt. Alles erfundene Beispielwerte','Bei „Ausgaben“ auf „Kontoauszug (PDF) einlesen“ tippen: Ein erfundener Beispiel-Auszug zeigt, wie die App bei jeder Ausgabe fragt. So geht es auch mit der Kreditkartenabrechnung','Oben auf ✨ tippen und den Copilot ausprobieren: eine der Beispielfragen antippen, mit 📷 einen Beispiel-Kassenzettel anhängen oder eine Karte speichern. In der Demo antworten vorbereitete Beispiele, keine echte KI','„Profil wechseln“ führt zur Profilwahl. Die Eltern-PIN in der Demo ist <b>1234</b>'])}
        {tips('kind',['Auf das Mikrofon tippen und mit dem Copilot sprechen: In der Demo tippt ihr dafür auf einen Satz, zum Beispiel „Ich wünsche mir ein Pferd“','Den großen Stern antippen und sich etwas wünschen: etwas zum Einkaufen, zum Unternehmen oder zum Essen','Auf 🎮 tippen und spielen: Buchstaben nachspuren, rechnen, die Uhr lernen oder Rätsel lösen (am besten mit Ton)','Eine Terminkarte antippen: Die App liest sie vor (Ton einschalten)','Monde zeigen, wie oft das Kind noch schlafen muss, die Uhr zeigt die Uhrzeit ohne Zahlen','Lange auf ⚙︎ oben rechts drücken, um das Profil zu wechseln'])}
        {tips('kueche',['Oben über „Woche (Std.) ▾“ eine von neun Ansichten wählen und mit den Pfeilen blättern. Im Monat wählt ihr Monat und Jahr direkt','„＋ Termin“ antippen oder an einem Tag über das ＋ ergänzen','Unten läuft ein Küchen-Timer als Torte ab. In echt stellt ihr ihn per Alexa, „Stopp“ beendet ihn','Über das Menü Einkaufsliste, Listen, Essensplan, KiTa-Speiseplan und Wünsche öffnen. Lenas Wünsche beantwortet ihr gleich hier','Ausgaben und Budgetplanung sind gesperrt: mit der Eltern-PIN <b>1234</b> entsperren. Nach zwei Minuten sperrt das Display wieder','Am Smartphone das Gerät quer halten oder die Demo im eigenen Fenster öffnen'])}
        <div class="demo-knoepfe"><button type="button" class="btn sec" id="demo-neu">↺ Demo neu starten</button><a class="btn sec" id="demo-voll" href="demo/app/?rolle=eltern" target="_blank" rel="noopener">Im eigenen Fenster öffnen ↗</a></div>
        <p class="note">Die Demo zeigt eine Beispielwoche im Dezember 2026. Mitteilungen aufs Smartphone, das Auslesen von Kassenzetteln und echten Kontoauszügen, das Abrufen echter KiTa-Speisepläne, Termin-Dateien, das Widget, Google-Kalender, Alexa und echte Antworten der KI im Copilot gibt es nur in der echten App. Alle Daten der Demo sind frei erfunden.</p>
      </aside>
    </div>
  </div>
</section>
{cta('demo.html')}
</main>
{FOOTER}
{VIDJS}
{DEMO_JS}
</body>
</html>
'''
    open('demo.html','w').write(html)
demo_page()

def appw_page(fn,title,desc,search,main,extra=''):
    html=f'''<!DOCTYPE html>
<html lang="de">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>{title} · Appwerkstatt</title>
{APPW_ICON}
<meta name="claude:search" content="{search}">
<meta name="description" content="{desc}">
<link href="fonts/poppins.css" rel="stylesheet">
<link href="css/site.css" rel="stylesheet">
</head>
<body>
{header(fn, tabs_on=False, brand=('produkte.html','Appwerkstatt'))}
<main>
{main}
</main>
{APPW_FOOTER}
{VIDJS}
{extra}
</body>
</html>
'''
    open(fn,'w').write(html)

appw_page('ortung.html','Ortungs-Halsketten für Kinder',
 'Halsketten mit Ortungs-Tag für Kinder: auf Weihnachtsmarkt, Volksfest und anderen Großveranstaltungen sehen Eltern, wo ihr Kind ist. Bald verfügbar.',
 'Unterseite der Appwerkstatt: Tag-Halsketten für Kinder zur Ortung auf Großveranstaltungen wie Weihnachtsmarkt oder Volksfest. Kurze Beschreibung und großer Hinweis, dass die Seite im Aufbau ist.',
 f'''<section class="band sub-hero">
  <div class="wrap">
    <div>
      <h1>Tag-Halsketten für Kinder</h1>
      <p class="lead">Auf dem Weihnachtsmarkt, dem Volksfest oder bei einem Stadtfest ist ein Kind schnell in der Menge verschwunden. Unsere Halsketten tragen einen kleinen Ortungs-Tag, so sehen Eltern auf dem Smartphone, wo ihr Kind gerade ist.</p>
      {checks(['Leicht und kindgerecht, mit Sicherheitsverschluss','Ortung über das eigene Smartphone','Gemacht für Großveranstaltungen wie Weihnachtsmarkt und Volksfest'])}
    </div>
  </div>
</section>
<section class="band soon">
  <div class="wrap">
    <p class="soon-big">Seite im Aufbau, in Kürze verfügbar</p>
    <p class="lead" style="margin:16px auto 0;text-align:center">Sie möchten informiert werden, sobald es losgeht? <a href="produkte.html#anfrage-produkt">Schreiben Sie uns</a>.</p>
  </div>
</section>''')

DRUCK_JS='''<script type="module" src="js/stl-viewer.min.js"></script>
<script>
{
const $=id=>document.getElementById(id);
const show=(cls,html)=>{$('d-msg').className='msg '+cls;$('d-msg').innerHTML=html};
$('druck').addEventListener('submit',async ev=>{
  ev.preventDefault();
  const f=ev.target;
  if(!$('d-name').value.trim()){show('err','Bitte geben Sie Ihren Namen an.');$('d-name').focus();return}
  if(!/^[^@\\s]+@[^@\\s]+\\.[^@\\s]+$/.test($('d-mail').value.trim())){show('err','Bitte geben Sie eine gültige E-Mail-Adresse an.');$('d-mail').focus();return}
  if(!$('d-text').value.trim()){show('err','Bitte beschreiben Sie kurz, was gedruckt werden soll.');$('d-text').focus();return}
  if(!$('d-ds').checked){show('err','Bitte stimmen Sie der Verarbeitung Ihrer Angaben zu.');$('d-ds').focus();return}
  $('d-send').disabled=true;show('','Wird gesendet …');
  try{
    const r=await fetch(f.action,{method:'POST',body:new FormData(f),headers:{'Accept':'application/json'}});
    const j=await r.json();
    if(!r.ok||!j.ok)throw new Error(j.fehler||'Fehler');
    show('ok','<b>Danke für Ihre Anfrage!</b> Wir melden uns per E-Mail. Die STL-Datei und gegebenenfalls den Farbplan können Sie uns dann als Antwort schicken.');
    f.reset();delete $('d-text').dataset.selbst;
  }catch(e){
    show('err','Die Anfrage konnte gerade nicht gesendet werden. Bitte versuchen Sie es später noch einmal oder schreiben Sie an <a href="mailto:kontakt@appwerkstatt.info">kontakt@appwerkstatt.info</a>.');
  }finally{$('d-send').disabled=false}
});
}
</script>'''
appw_page('3d-druck.html','3D-Druck',
 '3D-Druck in PLA oder PETG, ein- bis vierfarbig. STL-Datei im Browser ansehen, Gewicht und Richtpreis sofort berechnen und unverbindlich anfragen.',
 'Unterseite der Appwerkstatt zum 3D-Druck in PLA oder PETG. Enthält einen STL-Betrachter, der eine eigene STL-Datei im Browser anzeigt, das Materialgewicht schätzt und einen Richtpreis nach Material und Farbanzahl nennt, eine Preistabelle je kg, einen Link zur Modellsuche 3dsearch.net und ein Anfrageformular.',
 f'''<section class="band sub-hero">
  <div class="wrap">
    <div>
      <h1>3D-Druck nach Ihrer Vorlage</h1>
      <p class="lead">Wir drucken Ihre Modelle in PLA oder PETG, auf Wunsch bis zu vierfarbig. Laden Sie Ihre STL-Datei unten in den Betrachter, dann sehen Sie sofort das Modell, das ungefähre Materialgewicht und einen Richtpreis.</p>
      {checks(['PLA für Deko, Spielzeug und Prototypen','PETG für stabile, wärme- und wetterfestere Teile','Ein- bis vierfarbig, die Farbe jeder Fläche legen Sie selbst fest','Weitere Materialien auf Anfrage'])}
      <div class="cta" style="display:flex;flex-wrap:wrap;gap:12px;margin-top:26px"><a class="btn" href="#betrachter">STL-Datei ansehen</a><a class="btn sec" href="https://3dsearch.net/" target="_blank" rel="noopener">Modelle auf 3dsearch.net suchen ↗</a></div>
    </div>
  </div>
</section>
<section class="band alt" id="betrachter">
  <div class="wrap">
    <h2>STL-Betrachter und Preisrechner</h2>
    <p class="lead">Die Datei wird nur in Ihrem Browser geöffnet und nicht hochgeladen.</p>
    <div class="stl">
      <div class="stl-view" id="stl-view">
        <label class="stl-drop"><input type="file" id="stl-datei" accept=".stl,model/stl"><span><b>STL-Datei wählen</b> oder hierher ziehen</span></label>
        <p class="stl-tip" id="stl-tip">Ziehen zum Drehen, Scrollen oder zwei Finger zum Zoomen</p>
      </div>
      <aside class="sum stl-sum" aria-live="polite">
        <h3 id="stl-name">Noch keine Datei</h3>
        <div class="two">
          <label>Material<select id="stl-mat"><option value="PLA">PLA</option><option value="PETG">PETG</option></select></label>
          <label>Farben<select id="stl-farben"><option value="1">einfarbig</option><option value="2">zweifarbig</option><option value="3">dreifarbig</option><option value="4">vierfarbig</option></select></label>
        </div>
        <label>Füllung<select id="stl-fuell"><option value="15">15 % (Standard)</option><option value="30">30 % (stabiler)</option><option value="100">100 % (massiv)</option></select></label>
        <div class="stl-farbplan" id="stl-farbplan" hidden>
          <p class="stl-fp-titel">Farbaufteilung</p>
          <div class="stl-slots" id="stl-slots"></div>
          <div class="stl-mal" id="stl-mal" hidden>
            <p class="note">Farbe wählen, dann im Modell auf die Flächen tippen, die diese Farbe bekommen sollen. Mit „Grundkörper“ setzen Sie eine Fläche zurück.</p>
            <label>Antippen färbt<select id="stl-modus"><option value="flaeche">die zusammenhängende Fläche</option><option value="eben">nur die ebene Fläche</option><option value="pinsel">einen kleinen Bereich (Pinsel)</option></select></label>
            <div class="stl-btns"><button type="button" class="btn sec" id="stl-undo">Rückgängig</button><button type="button" class="btn sec" id="stl-reset">Alles zurücksetzen</button><button type="button" class="btn sec" id="stl-3mf">Farbplan (3MF) speichern</button></div>
          </div>
        </div>
        <ul class="lines">
          <li><span>Maße</span><span id="stl-mass">–</span></li>
          <li><span>Volumen des Modells</span><span id="stl-vol">–</span></li>
          <li><span>Materialgewicht</span><span id="stl-gew">–</span></li>
          <li><span>Druck</span><span id="stl-druck">–</span></li>
          <li id="stl-mehr-li" hidden><span>Aufschlag Farbwechsel (+50 %)</span><span id="stl-mehr">–</span></li>
          <li><span>Verpackung und Versand</span><span>6,19 €</span></li>
        </ul>
        <div class="total"><span>Richtpreis gesamt</span><strong id="stl-preis">–</strong></div>
        <div class="stl-warn" id="stl-warn" hidden>
          <p><b>⚠ Farbwechsel innerhalb einer Schicht</b></p>
          <p id="stl-warn-text"></p>
          <details><summary>Warum ist das so viel aufwendiger?</summary>
            <p>Der Drucker baut das Teil Schicht für Schicht auf, jede Schicht ist 0,2 mm hoch, und er hat nur eine Düse. Für jede andere Farbe schneidet er das Filament ab, zieht es zurück, führt die neue Farbe ein und spült die Düse durch, bis keine Reste der alten Farbe mehr herauskommen. Das dauert jedes Mal ein bis zwei Minuten und verbraucht Material.</p>
            <p>Wechselt die Farbe nur von einer Schicht zur nächsten (zum Beispiel unten rot, oben weiß), passiert das nur wenige Male. Liegen dagegen in einer Schicht mehrere Farben nebeneinander, muss er in jeder dieser Schichten hin und her wechseln. Bei 0,2 mm sind das schnell Hunderte Wechsel: Der Druck dauert ein Vielfaches länger, es fällt deutlich mehr Spülmaterial an, ein zusätzlicher Spülturm wird mitgedruckt, und die Farbgrenzen müssen sorgfältig eingestellt werden. Deshalb berechnen wir dafür 50 % Mehraufwand auf den Druck.</p>
          </details>
        </div>
        <p class="note" id="stl-satz">Preis je kg nach Material und Farben</p>
        <p class="note" id="stl-hinweis"></p>
        <p class="msg err" id="stl-fehler" role="status" style="padding:0;background:none;border:0"></p>
        <p class="indik"><b>Nur zur Orientierung:</b> Das Gewicht ist geschätzt (Außenhaut 1,2 mm plus Füllung, Maße in Millimetern). Der tatsächliche Preis hängt vom Modell ab und kann abweichen.</p>
      </aside>
    </div>
  </div>
</section>
<section class="band">
  <div class="wrap">
    <h2>Preise je Kilogramm</h2>
    <div class="ptab-wrap"><table class="ptab">
      <thead><tr><th>Farben</th><th>PLA</th><th>PETG</th></tr></thead>
      <tbody>
        <tr><td>einfarbig</td><td>50 €</td><td>70 €</td></tr>
        <tr><td>zweifarbig</td><td>100 €</td><td>150 €</td></tr>
        <tr><td>dreifarbig</td><td>150 €</td><td>200 €</td></tr>
        <tr><td>vierfarbig</td><td>250 €</td><td>350 €</td></tr>
      </tbody>
    </table></div>
    <p class="note" style="margin-top:12px">Endpreise je Kilogramm verdrucktem Material, zuzüglich 6,19 € für Verpackung und Versand je Sendung. Müssen innerhalb einer Schicht mehrere Farben gedruckt werden, kommen 50 % Mehraufwand auf den Druck hinzu. Gemäß § 19 UStG wird keine Umsatzsteuer berechnet.</p>
  </div>
</section>
<section class="band alt">
  <div class="wrap">
    <h2>Noch kein Modell?</h2>
    <p class="lead">Auf <a href="https://3dsearch.net/" target="_blank" rel="noopener">3dsearch.net</a> durchsuchen Sie viele Modell-Plattformen auf einmal. Laden Sie dort eine STL-Datei herunter und ziehen Sie sie oben in den Betrachter. Bitte achten Sie auf die Lizenz des Modells.</p>
    <a class="btn" href="https://3dsearch.net/" target="_blank" rel="noopener">Zu 3dsearch.net ↗</a>
  </div>
</section>
<section class="band" id="druck-anfrage">
  <div class="wrap narrow">
    <h2>Druck anfragen</h2>
    <p class="lead">Ihre Auswahl aus dem Betrachter steht schon im Feld. Wir melden uns per E-Mail, die STL-Datei und bei mehreren Farben den gespeicherten Farbplan (3MF) schicken Sie uns dann als Antwort.</p>
    <form id="druck" class="card-form" action="kontakt.php" method="post" novalidate>
      <input type="hidden" name="art" value="druck">
      <div class="two">
        <label>Name<input type="text" id="d-name" name="name" autocomplete="name" required></label>
        <label>E-Mail<input type="email" id="d-mail" name="email" autocomplete="email" required></label>
      </div>
      <label>Telefon (optional)<input type="tel" id="d-tel" name="telefon" autocomplete="tel"></label>
      <label>Ihre Anfrage<textarea id="d-text" name="nachricht" required rows="8" placeholder="Was soll gedruckt werden? Material, Farben, Stückzahl"></textarea></label>
      <label class="hp" aria-hidden="true">Bitte leer lassen<input type="text" name="website" tabindex="-1" autocomplete="off"></label>
      <label class="check"><input type="checkbox" id="d-ds" name="datenschutz" required><span>Ich bin einverstanden, dass meine Angaben zur Bearbeitung der Anfrage verwendet werden. Mehr in der <a href="datenschutz.html">Datenschutzerklärung</a>.</span></label>
      <button class="btn" type="submit" id="d-send">Druck unverbindlich anfragen</button>
      <div id="d-msg" role="status"></div>
    </form>
  </div>
</section>''', DRUCK_JS)

# ---------- Über mich ----------
def station(zeit,titel,ort,punkte):
    li=''.join(f'<li>{p}</li>' for p in punkte)
    return f'<li class="tl-item"><span class="tl-zeit">{zeit}</span><div class="tl-body"><h3>{titel}</h3><p class="tl-ort">{ort}</p>{f"<ul>{li}</ul>" if punkte else ""}</div></li>'
appw_page('ueber-mich.html','Über mich',
 'Patrick Mack, Ingenieur (M. Eng.) aus Landshut: Werdegang, Erfahrung und Kenntnisse des Entwicklers hinter Familiendashboard und Appwerkstatt.',
 'Über-mich-Seite von Patrick Mack, dem Entwickler hinter Familiendashboard und Appwerkstatt: Kurzvorstellung, beruflicher Werdegang als Ingenieur in der Fahrzeugentwicklung, Studium an der HAW Landshut, Auslandssemester in Mexiko, Engagement in der Formula Student sowie Kenntnisse in Programmiersprachen und Fremdsprachen.',
 f'''<section class="band sub-hero">
  <div class="wrap">
    <div>
      <h1>Über mich</h1>
      <p class="lead">Ich bin Patrick Mack, Ingenieur (Master of Engineering) aus Landshut. Meine Haupttätigkeit: Ich bin Entwicklungsingenieur bei einem deutschen Automobilhersteller, entwickle dort das Bordnetz von Fahrzeugen und plane das Budget meiner Abteilung. Nebenberuflich baue ich in der Appwerkstatt Software, die den Alltag leichter macht. Angefangen hat es mit dem Familiendashboard für meine eigene Familie.</p>
      {checks(['Haupttätigkeit in der Fahrzeugentwicklung, die Appwerkstatt läuft nebenberuflich','Strukturiert wie in der Fahrzeugentwicklung: klare Anforderungen, saubere Umsetzung, gründlich getestet','Erfahrung in Budget- und Investitionsplanung, die in die Budgetplanung der App eingeflossen ist','Programmierung in Python, C und Visual Basic, dazu Web-Apps und 3D-Druck'])}
    </div>
    <div class="media"><figure class="portrait"><img src="img/patrick-mack.webp" alt="Porträt von Patrick Mack" width="600" height="737"></figure></div>
  </div>
</section>
<section class="band alt">
  <div class="wrap narrow">
    <h2>Beruflicher Werdegang</h2>
    <ol class="tl">
      {station('seit 06/2019','Entwicklungsingenieur (Haupttätigkeit)','Deutscher Automobilhersteller, München',['SE-Teamleiter für die geometrische Gestaltung und Integration des Bordnetzes','Bis 12/2021 für die Frontantriebsarchitektur, seit 01/2022 für eine neue BEV-Plattform','Seit 01/2025 Budgetplanung und Periodensteuerung der Abteilung'])}
      {station('01/2019 – 05/2019','Masterarbeit','Deutscher Automobilhersteller, München',['Virtuelle Absicherung des Bordnetzes','Test und Validierung neuer Simulationsmethoden'])}
      {station('01/2018 – 12/2018','Werkstudent','Deutscher Automobilhersteller, Garching',['Planung und Steuerung des Fahrzeugmusterbaus','Budget- und Investitionsplanung'])}
      {station('08/2017 – 12/2017','Bachelorarbeit','Deutscher Automobilhersteller, Garching',['Analyse präventiver Qualitätsmethoden','Weiterentwicklung des Lastenheftprozesses'])}
      {station('09/2016 – 02/2017','Praxissemester','Deutscher Automobilhersteller, Dingolfing',['Produkt- und Prozessplanung im Karosseriebau'])}
      {station('10/2015 – 03/2018','Tutor „Elektronik und Messtechnik“','HAW Landshut',['Vorlesungsinhalte vertiefen, erklären und präsentieren'])}
    </ol>
  </div>
</section>
<section class="band">
  <div class="wrap narrow">
    <h2>Studium</h2>
    <ol class="tl">
      {station('03/2018 – 05/2019','Master of Engineering, Bordnetzentwicklung','HAW Landshut, Note 1,4',[])}
      {station('08/2014 – 03/2018','Bachelor of Engineering, Automobilwirtschaft und -technik','HAW Landshut, Note 1,2',[])}
      {station('08/2014 – 01/2015','Auslandssemester','Universidad Popular Autónoma del Estado de Puebla (UPAEP), Mexiko',[])}
      {station('2016 – 2018','Vorstandsvorsitzender, LA eRacing e.V.','Studentischer Motorsportverein der Formula Student',['Konstruktion und Bau eines elektrischen Rennwagens'])}
    </ol>
  </div>
</section>
<section class="band alt">
  <div class="wrap narrow">
    <h2>Kenntnisse</h2>
    <div class="facts">
      <div><span>Programmiersprachen</span><b>Python, C, Visual Basic</b></div>
      <div><span>Sprachen</span><b>Deutsch, Englisch (B2), Spanisch (B2), Latinum</b></div>
      <div><span>Schwerpunkte</span><b>Bordnetzentwicklung, Projekt- und Budgetsteuerung, Web-Apps, 3D-Druck</b></div>
    </div>
    <div class="cta" style="display:flex;flex-wrap:wrap;gap:12px;margin-top:28px"><a class="btn" href="produkte.html#anfrage-produkt">Projekt anfragen</a><a class="btn sec" href="index.html">Zum Familiendashboard</a></div>
  </div>
</section>''')
