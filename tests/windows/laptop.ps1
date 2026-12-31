# Laptop-Skripte unter echtem Windows PowerShell 5.1 gegen einen WebDAV-Server von rclone (statt Nextcloud) prüfen.
$ErrorActionPreference = 'Stop'
function Pruefe($ok, $was) { if (-not $ok) { throw "FEHLGESCHLAGEN: $was" }; Write-Host "ok  $was" }
$root = (Resolve-Path "$PSScriptRoot\..\..").Path
$t = Join-Path $env:RUNNER_TEMP 'laptop test'   # mit Leerzeichen, wie bei echten Ordnern
$srv = "$t\server"; $ssd = "$t\ssd"; $skripte = "$t\storage-share"
New-Item -ItemType Directory -Force $srv, $ssd, "$t\bilder", "$t\bilder-abbruch" | Out-Null
Copy-Item "$root\deploy\storage-share" $skripte -Recurse
Copy-Item "$skripte\ordner.example.txt" "$skripte\ordner.txt"
$dav = Start-Process rclone -PassThru -NoNewWindow -ArgumentList "serve webdav `"$srv`" --addr 127.0.0.1:8899 --user patrick --pass geheim --baseurl /remote.php/dav/files/patrick --dir-cache-time 0s"
Start-Sleep 3
try {
    powershell.exe -NoProfile -ExecutionPolicy Bypass -File "$skripte\storage-share.ps1" -Aktion Einrichten -Adresse http://127.0.0.1:8899 -Benutzer patrick -AppPasswort geheim -SsdPfad "$ssd\Storage-Share-Kopie"
    Pruefe ($LASTEXITCODE -eq 0) 'Einrichten'
    $alt = (Get-Date).Year - 3
    New-Item -ItemType Directory -Force "$srv\Dokumente\Banken\Beispielbank\$alt" | Out-Null
    Set-Content "$srv\Dokumente\Banken\Beispielbank\$alt\Auszug März.pdf" 'alt'
    $zufall = New-Object byte[] 4MB; (New-Object Random).NextBytes($zufall)
    1..12 | ForEach-Object { [IO.File]::WriteAllBytes("$srv\Archiv\Bilder und Videos\Bild $_.jpg", $zufall) }

    $env:SSA_TEST = "$PSScriptRoot\assistent-hook.ps1"; $env:SSA_SSD = $ssd; $env:RCLONE_BWLIMIT = '8M'
    function Starte-Assistent($bilder) {
        $env:SSA_BILDER = $bilder
        & cmd.exe /c "`"$skripte\SSD-Assistent.cmd`""
        # Der Batch-Teil kehrt sofort zurück; fertig ist das Fenster, wenn protokoll.txt da ist und nichts mehr läuft
        foreach ($i in 1..120) { Start-Sleep 1; if ((Test-Path "$bilder\protokoll.txt") -and -not (Get-CimInstance Win32_Process -Filter "Name='powershell.exe'" | Where-Object CommandLine -match 'SSA_DATEI')) { break } }
        if (Test-Path "$bilder\verlauf.txt") { Get-Content "$bilder\verlauf.txt" -Encoding UTF8 | Out-Host }
        if (Test-Path "$bilder\protokoll.txt") { Get-Content "$bilder\protokoll.txt" -Encoding UTF8 | Out-Host }
        [IO.File]::ReadAllText("$bilder\verlauf.txt")
    }
    $env:SSA_ABBRUCH = '1'
    $v = Starte-Assistent "$t\bilder-abbruch"
    Pruefe ($v -match 'laeuft-fortschritt' -and $v -match 'Abgebrochen') 'Fortschritt und Abbrechen'
    Pruefe (-not (Get-ChildItem "$ssd\Storage-Share-Kopie\Aktuell" -Recurse -Filter '*.partial')) 'keine halben Dateien'
    & subst.exe S: /D
    $env:SSA_ABBRUCH = $null
    $v = Starte-Assistent "$t\bilder"
    Pruefe ($v -match 'fertig und geprüft \| Ein Jahresordner ist ins Archiv') 'Sicherung und Archiv'
    Pruefe ($v -match 'ende-\d \| Du kannst die SSD jetzt abstecken') 'Auswerfen'
    Pruefe (Test-Path "$srv\Archiv\Dokumente\Banken\Beispielbank\$alt\Auszug März.pdf") 'archiviert auf dem Server'
    Pruefe (Test-Path "$ssd\Storage-Share-Kopie\Aktuell\Archiv\Dokumente\Banken\Beispielbank\$alt\Auszug März.pdf") 'archiviert auf der SSD'
    Pruefe (@(Get-ChildItem "$ssd\Storage-Share-Kopie\Aktuell\Archiv\Bilder und Videos").Count -eq 12) 'alle Dateien auf der SSD'
    Pruefe (Test-Path "$srv\Familiendashboard\SSD-Kopie\letzte.txt") 'der App gemeldet'
    Pruefe ([IO.File]::ReadAllText("$t\bilder\protokoll.txt") -match 'Kopie prüfen') 'Umlaute'
} finally { Stop-Process -Id $dav.Id -Force -ErrorAction SilentlyContinue; & subst.exe S: /D | Out-Null }
exit 0
