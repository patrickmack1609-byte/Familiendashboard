<#
Storage Share am Windows-Laptop (docs/storage-share.md):
  1-Einrichten.cmd      Zugang speichern, Ordner anlegen, SSD vorbereiten (einmal)
  2-SSD-Kopie.cmd       einmal im Monat: Kopie auf die SSD, danach alte Jahresordner ins Archiv

Die Kopie überschreibt und löscht auf der SSD nichts endgültig: Was auf dem Storage Share geändert oder gelöscht wurde,
liegt danach auf der SSD unter "Geändert und gelöscht\DATUM". Archiviert wird erst nach einer fehlerfreien Kopie.
#>
param(
    [ValidateSet('Einrichten', 'Kopie')][string]$Aktion = 'Kopie',
    # Die folgenden Angaben braucht nur der automatische Test
    [string]$Rclone = 'rclone', [string]$SsdPfad = '', [string]$Jahr = '',
    [string]$Adresse = '', [string]$Benutzer = '', [string]$AppPasswort = ''
)
$ErrorActionPreference = 'Stop'
$OutputEncoding = [Console]::OutputEncoding = New-Object System.Text.UTF8Encoding $false
$Remote = 'storageshare'
$Merker = 'storage-share-kopie.txt'
$AppOrdner = 'Familiendashboard'
# Erwartbare Meldungen ("Ordner gibt es nicht mehr") hierhin statt auf den Bildschirm
$Protokoll = Join-Path ([System.IO.Path]::GetTempPath()) 'storage-share-rclone.log'

function Stopp([string]$Text) { throw [System.InvalidOperationException]::new($Text) }

function Rclone-Lauf([string[]]$Argumente, [string]$Fehler) {
    & $Rclone @Argumente | Out-Host
    if ($LASTEXITCODE -ne 0) { Stopp $Fehler }
}

# Zeilen aus ordner.txt: Pfad und (oder leer) Jahre
function Lies-Ordner {
    $datei = Join-Path $PSScriptRoot 'ordner.txt'
    if (-not (Test-Path -LiteralPath $datei)) { Stopp "Es fehlt die Datei $datei." }
    foreach ($zeile in [System.IO.File]::ReadAllLines($datei)) {
        $zeile = $zeile.Trim()
        if ($zeile -eq '' -or $zeile.StartsWith('#')) { continue }
        $teile = $zeile.Split('|')
        $pfad = (($teile[0].Trim() -split '/') | ForEach-Object { $_.Trim() }) -join '/'
        $jahre = 0
        if ($teile.Count -gt 2 -or $pfad -match '[\\:*?"<>]|//|^/|/$|(^|/)\.\.?(/|$)' -or
            ($teile.Count -eq 2 -and (-not [int]::TryParse($teile[1].Trim(), [ref]$jahre) -or $jahre -lt 1))) {
            Stopp "ordner.txt: Zeile nicht verstanden: $zeile"
        }
        # Der Ordner der App bleibt unberührt, das Archiv wird nicht noch einmal archiviert
        if ($jahre -and $pfad -match "^(Archiv|$AppOrdner)(/|$)") { Stopp "ordner.txt: Für $pfad geht keine Archivregel." }
        [pscustomobject]@{ Pfad = $pfad; Jahre = $jahre }
    }
}

# SSD am Merker erkennen, der Laufwerksbuchstabe darf wechseln
function Finde-Ssd {
    if ($SsdPfad) { $orte = @($SsdPfad) }
    else { $orte = @([System.IO.DriveInfo]::GetDrives() | Where-Object { $_.IsReady } | ForEach-Object { Join-Path $_.Name 'Storage-Share-Kopie' }) }
    @($orte | Where-Object { Test-Path -LiteralPath (Join-Path $_ $Merker) })
}

function Einrichten {
    if (-not (Get-Command $Rclone -ErrorAction SilentlyContinue)) {
        Stopp "Das Programm rclone fehlt. Im Terminal eingeben: winget install Rclone.Rclone  Danach das Terminal schließen und hier neu starten."
    }
    $ordner = @(Lies-Ordner)
    if (-not $Adresse) { $script:Adresse = Read-Host 'Adresse des Storage Share (z. B. https://nx12345.your-storageshare.de)' }
    if (-not $Benutzer) { $script:Benutzer = Read-Host 'Dein Benutzername dort' }
    if (-not $AppPasswort) {
        $sicher = Read-Host 'App-Passwort für diesen Laptop' -AsSecureString
        $script:AppPasswort = [System.Net.NetworkCredential]::new('', $sicher).Password
    }
    $basis = $Adresse.Trim().TrimEnd('/')
    if ($basis -notmatch '^https://[^/]+$' -and $basis -notmatch '^http://127\.0\.0\.1:\d+$') { Stopp 'Die Adresse muss mit https:// beginnen und ohne weiteren Pfad enden.' }
    $name = [uri]::EscapeDataString($Benutzer.Trim())
    & $Rclone config create $Remote webdav "url=$basis/remote.php/dav/files/$name" vendor=nextcloud "user=$($Benutzer.Trim())" "pass=$($AppPasswort.Trim())" --obscure | Out-Null
    if ($LASTEXITCODE -ne 0) { Stopp 'Zugang konnte nicht gespeichert werden.' }
    Rclone-Lauf @('lsd', "${Remote}:", '--quiet') 'Anmeldung am Storage Share klappt nicht. Bitte Adresse, Benutzer und App-Passwort prüfen.'

    Write-Host 'Ordner werden angelegt (vorhandene bleiben, wie sie sind) ...'
    $alle = @($ordner | ForEach-Object { $_.Pfad }) + $AppOrdner
    # "alle Ordner aus Dokumente auch im Archiv"
    $alle += @($ordner | Where-Object { $_.Pfad -match '^Dokumente(/|$)' } | ForEach-Object { "Archiv/$($_.Pfad)" })
    foreach ($p in ($alle | Select-Object -Unique)) { Rclone-Lauf @('mkdir', "${Remote}:$p") "Ordner $p konnte nicht angelegt werden." }
    Write-Host "$(@($alle | Select-Object -Unique).Count) Ordner sind da."

    if (@(Finde-Ssd).Count -eq 0) {
        $ziel = $SsdPfad
        if (-not $ziel) {
            [System.IO.DriveInfo]::GetDrives() | Where-Object { $_.IsReady } | ForEach-Object { Write-Host ("  {0}  {1}  {2:N0} GB frei" -f $_.Name, $_.VolumeLabel, ($_.AvailableFreeSpace / 1GB)) }
            $b = (Read-Host 'Buchstabe der SSD (Enter = später)').Trim().TrimEnd(':', '\')
            if ($b -eq '') { Write-Host 'SSD noch nicht vorbereitet. Dafür später 1-Einrichten.cmd noch einmal starten.'; return }
            if ($b -notmatch '^[A-Za-z]$' -or "${b}:" -eq $env:SystemDrive) { Stopp 'Bitte den Buchstaben der SSD angeben, nicht das Windows-Laufwerk.' }
            $ziel = "${b}:\Storage-Share-Kopie"
        }
        New-Item -ItemType Directory -Force -Path $ziel | Out-Null
        [System.IO.File]::WriteAllText((Join-Path $ziel $Merker), "An dieser Datei erkennt 2-SSD-Kopie.cmd die richtige SSD. Bitte nicht löschen.`r`n")
        Write-Host "SSD vorbereitet: $ziel"
    }
    Write-Host 'Fertig eingerichtet.' -ForegroundColor Green
}

# Jahresordner unter den Regeln finden: @{ Von; Nach }
function Finde-Altes($Ordner) {
    $heute = if ($Jahr) { [int]$Jahr } else { (Get-Date).Year }
    foreach ($regel in ($Ordner | Where-Object { $_.Jahre })) {
        $liste = @(& $Rclone lsf "${Remote}:$($regel.Pfad)" --dirs-only -R --log-file $Protokoll)
        if ($LASTEXITCODE -eq 3) { continue }   # Ordner gibt es nicht (mehr)
        if ($LASTEXITCODE -ne 0) { Stopp "Ordner $($regel.Pfad) konnte nicht gelesen werden." }
        foreach ($d in $liste) {
            $rel = $d.TrimEnd('/')
            $teile = $rel -split '/'
            $letzter = $teile[-1]
            if ($letzter -notmatch '^(19|20)\d\d$') { continue }
            # 2023/2024: nur der oberste Jahresordner zählt
            if (@($teile | Select-Object -SkipLast 1 | Where-Object { $_ -match '^(19|20)\d\d$' }).Count) { continue }
            # Regel eines genaueren Ordners geht vor
            $voll = "$($regel.Pfad)/$rel"
            $genau = $Ordner | Where-Object { $_.Jahre -and $voll.StartsWith("$($_.Pfad)/") } | Sort-Object { $_.Pfad.Length } | Select-Object -Last 1
            if ($genau.Pfad -ne $regel.Pfad) { continue }
            if ([int]$letzter + $regel.Jahre -lt $heute) { [pscustomobject]@{ Von = $voll; Nach = "Archiv/$voll" } }
        }
    }
}

function Kopie {
    $ordner = @(Lies-Ordner)
    $ssd = @(Finde-Ssd)
    if ($ssd.Count -eq 0) { Stopp 'Die SSD ist nicht angesteckt oder noch nicht vorbereitet (1-Einrichten.cmd).' }
    if ($ssd.Count -gt 1) { Stopp "Es sind mehrere vorbereitete Laufwerke angesteckt: $($ssd -join ', '). Bitte nur eins." }
    $aktuell = Join-Path $ssd[0] 'Aktuell'
    $stempel = Get-Date -Format 'yyyy-MM-dd_HHmm'
    $weg = Join-Path (Join-Path $ssd[0] 'Geändert und gelöscht') $stempel
    $beginn = (Get-Date).ToUniversalTime().ToString("yyyy-MM-dd'T'HH:mm:ss'Z'")

    Write-Host "1/3 Kopie auf die SSD ($aktuell). Das erste Mal dauert es lange, danach geht es schnell."
    Rclone-Lauf @('sync', "${Remote}:", $aktuell, '--backup-dir', $weg, '--create-empty-src-dirs', '--progress', '--stats-one-line') 'Die Kopie ist nicht vollständig. Bitte noch einmal starten, sie macht dort weiter.'
    Write-Host ''
    Write-Host '2/3 Kopie prüfen ...'
    Rclone-Lauf @('check', "${Remote}:", $aktuell, '--quiet') 'Die Kopie stimmt nicht mit dem Storage Share überein. Bitte noch einmal starten.'
    # Die Dateien der App werden Byte für Byte verglichen: danach darf die App alte Belege auf Strato löschen
    Rclone-Lauf @('check', "${Remote}:$AppOrdner", (Join-Path $aktuell $AppOrdner), '--download', '--quiet') 'Die Kopie der App-Dateien stimmt nicht. Bitte noch einmal starten.'
    $notiz = [System.IO.Path]::GetTempFileName()
    try {
        [System.IO.File]::WriteAllText($notiz, "$beginn`n")
        Rclone-Lauf @('copyto', $notiz, "${Remote}:$AppOrdner/SSD-Kopie/letzte.txt", '--ignore-times', '--quiet') 'Die Kopie ist fertig, konnte der App aber nicht gemeldet werden.'
    } finally { Remove-Item -LiteralPath $notiz }

    Write-Host '3/3 Alte Jahresordner ins Archiv ...'
    $altes = @(Finde-Altes $ordner)
    foreach ($a in $altes) {
        Write-Host "  $($a.Von)  ->  $($a.Nach)"
        # Gibt es im Archiv schon eine gleichnamige Datei, bleibt die neue, wo sie ist
        Rclone-Lauf @('move', "${Remote}:$($a.Von)", "${Remote}:$($a.Nach)", '--ignore-existing', '--create-empty-src-dirs', '--delete-empty-src-dirs', '--quiet') "Archivieren hat nicht geklappt: $($a.Von)"
        $rest = @(& $Rclone lsf "${Remote}:$($a.Von)" -R --files-only --log-file $Protokoll)
        if ($rest.Count) {
            Write-Host "    $($rest.Count) Datei(en) gibt es im Archiv schon mit demselben Namen. Sie bleiben in $($a.Von), bitte selbst ansehen." -ForegroundColor Yellow
            continue
        }
        & $Rclone rmdirs "${Remote}:$($a.Von)" --log-file $Protokoll
        # Auf der SSD genauso verschieben, sonst würde nächstes Mal alles neu geladen
        $lokal = Join-Path $aktuell $a.Von
        if (Test-Path -LiteralPath $lokal) {
            Rclone-Lauf @('move', $lokal, (Join-Path $aktuell $a.Nach), '--ignore-existing', '--create-empty-src-dirs', '--delete-empty-src-dirs', '--quiet') "Archivieren auf der SSD hat nicht geklappt: $lokal"
            if (Test-Path -LiteralPath $lokal) { & $Rclone rmdirs $lokal --log-file $Protokoll }
        }
    }
    if ($altes.Count -eq 0) { Write-Host '  nichts zu archivieren' }
    Write-Host 'Fertig. Du kannst die SSD jetzt auswerfen und abstecken.' -ForegroundColor Green
}

try {
    if ($Aktion -eq 'Einrichten') { Einrichten } else { Kopie }
    exit 0
} catch {
    Write-Host "FEHLER: $($_.Exception.Message)" -ForegroundColor Red
    exit 1
}
