@echo off
rem SSD-Assistent: Fenster fuer die monatliche SSD-Kopie. Muss im selben Ordner liegen wie storage-share.ps1.
rem Diese Datei ist Batch und PowerShell zugleich: Der Batch-Teil startet alles, was unter der Zeile #PS# steht.
setlocal
set "SSA_DATEI=%~f0"
set "SSA_ORDNER=%~dp0"
if not exist "%~dp0storage-share.ps1" (
  echo Diese Datei gehoert in den Ordner "storage-share", neben storage-share.ps1.
  pause
  exit /b 1
)
start "" conhost.exe powershell.exe -NoProfile -STA -ExecutionPolicy Bypass -WindowStyle Hidden -Command "& ([scriptblock]::Create(([IO.File]::ReadAllText($env:SSA_DATEI, [Text.Encoding]::UTF8) -split '(?m)^#PS#\r?$', 2)[1]))"
exit /b 0
#PS#
$ErrorActionPreference = 'Stop'
Add-Type -AssemblyName PresentationFramework, PresentationCore, WindowsBase, System.Net.Http

[xml]$xaml = @'
<Window xmlns="http://schemas.microsoft.com/winfx/2006/xaml/presentation" xmlns:x="http://schemas.microsoft.com/winfx/2006/xaml"
        Title="SSD-Assistent" Width="600" SizeToContent="Height" ResizeMode="CanMinimize" WindowStartupLocation="CenterScreen"
        Background="#F3F6FB" FontFamily="Segoe UI" FontSize="14" Foreground="#1B2A41">
  <Window.Resources>
    <Style TargetType="Button">
      <Setter Property="Foreground" Value="White"/><Setter Property="Background" Value="#1F6FEB"/>
      <Setter Property="FontSize" Value="16"/><Setter Property="FontWeight" Value="SemiBold"/>
      <Setter Property="Padding" Value="24,11"/><Setter Property="Cursor" Value="Hand"/>
      <Setter Property="Template"><Setter.Value><ControlTemplate TargetType="Button">
        <Border x:Name="b" Background="{TemplateBinding Background}" CornerRadius="10" Padding="{TemplateBinding Padding}">
          <ContentPresenter HorizontalAlignment="Center" VerticalAlignment="Center"/></Border>
        <ControlTemplate.Triggers>
          <Trigger Property="IsMouseOver" Value="True"><Setter TargetName="b" Property="Opacity" Value="0.88"/></Trigger>
          <Trigger Property="IsKeyboardFocused" Value="True"><Setter TargetName="b" Property="BorderBrush" Value="#1B2A41"/><Setter TargetName="b" Property="BorderThickness" Value="2"/></Trigger>
          <Trigger Property="IsEnabled" Value="False"><Setter TargetName="b" Property="Background" Value="#B8C4D6"/></Trigger>
        </ControlTemplate.Triggers></ControlTemplate></Setter.Value></Setter>
    </Style>
  </Window.Resources>
  <StackPanel>
    <Border Padding="28,22">
      <Border.Background><LinearGradientBrush StartPoint="0,0" EndPoint="1,1"><GradientStop Color="#1F6FEB" Offset="0"/><GradientStop Color="#0B3D91" Offset="1"/></LinearGradientBrush></Border.Background>
      <StackPanel>
        <TextBlock Text="Sicherung auf die SSD" FontSize="25" FontWeight="SemiBold" Foreground="White"/>
        <TextBlock x:Name="Letzte" Margin="0,5,0,0" Foreground="#DCE8FF"/>
      </StackPanel>
    </Border>
    <Border Background="White" CornerRadius="14" Margin="22,20,22,0" Padding="22,10"><StackPanel x:Name="Schritte"/></Border>
    <Border Background="White" CornerRadius="14" Margin="22,14,22,0" Padding="22,18">
      <StackPanel>
        <TextBlock x:Name="Meldung" FontSize="17" FontWeight="SemiBold" TextWrapping="Wrap"/>
        <TextBlock x:Name="Zusatz" Margin="0,5,0,0" Foreground="#53627A" TextWrapping="Wrap"/>
        <ProgressBar x:Name="Balken" Height="12" Margin="0,14,0,0" Foreground="#1F6FEB" Background="#E3EAF5" BorderThickness="0" Visibility="Collapsed"/>
      </StackPanel>
    </Border>
    <StackPanel Orientation="Horizontal" HorizontalAlignment="Center" Margin="22,18,22,0">
      <Button x:Name="Haupt" MinWidth="230"/>
      <Button x:Name="Neben" Margin="12,0,0,0" Background="#5B6B84" Visibility="Collapsed"/>
    </StackPanel>
    <Expander x:Name="Details" Header="Einzelheiten" Margin="24,14,24,18" Foreground="#53627A">
      <TextBox x:Name="Protokoll" Height="150" Margin="0,8,0,0" IsReadOnly="True" TextWrapping="Wrap" VerticalScrollBarVisibility="Auto"
               FontFamily="Consolas" FontSize="12" BorderBrush="#D5DEEC"/>
    </Expander>
  </StackPanel>
</Window>
'@
$fenster = [Windows.Markup.XamlReader]::Load((New-Object System.Xml.XmlNodeReader $xaml))
$u = @{}
foreach ($n in 'Letzte', 'Schritte', 'Meldung', 'Zusatz', 'Balken', 'Haupt', 'Neben', 'Details', 'Protokoll') { $u[$n] = $fenster.FindName($n) }

# Alles, was sich ändert, an einer Stelle (Ereignisse laufen in eigenen Gültigkeitsbereichen)
$s = @{
    Zustand = ''; Ssd = $null; Prozess = $null; Schritt = 0; Zeilen = 0; Abgebrochen = $false; Anfrage = $null; Port = 0
    Aus = Join-Path ([IO.Path]::GetTempPath()) 'ssd-assistent-ausgabe.txt'; Err = Join-Path ([IO.Path]::GetTempPath()) 'ssd-assistent-fehler.txt'
    Merker = Join-Path $env:LOCALAPPDATA 'SSD-Assistent\letzte-kopie.txt'; Archiviert = 0; Zeichen = @(); Texte = @()
}
$de = [Globalization.CultureInfo]::GetCultureInfo('de-DE')
$handler = New-Object System.Net.Http.HttpClientHandler
$handler.UseProxy = $false
$web = New-Object System.Net.Http.HttpClient $handler
$web.Timeout = [TimeSpan]::FromSeconds(5)

function Farbe([string]$c) { [Windows.Media.BrushConverter]::new().ConvertFromString($c) }

# Schrittliste aufbauen
$namen = 'SSD anstecken', 'Neue und geänderte Dateien kopieren', 'Kopie prüfen', 'Alte Jahresordner ins Archiv räumen', 'SSD abstecken'
foreach ($i in 0..4) {
    $zeile = New-Object Windows.Controls.StackPanel -Property @{ Orientation = 'Horizontal'; Margin = '0,8,0,8' }
    $kreis = New-Object Windows.Controls.Border -Property @{ Width = 30; Height = 30; CornerRadius = 15 }
    $kreis.Child = New-Object Windows.Controls.TextBlock -Property @{ HorizontalAlignment = 'Center'; VerticalAlignment = 'Center'; FontWeight = 'Bold' }
    $text = New-Object Windows.Controls.TextBlock -Property @{ Text = $namen[$i]; Margin = '14,0,0,0'; VerticalAlignment = 'Center'; FontSize = 15 }
    [void]$zeile.Children.Add($kreis); [void]$zeile.Children.Add($text); [void]$u.Schritte.Children.Add($zeile)
    $s.Zeichen += $kreis; $s.Texte += $text
}

# Schritte vor $aktiv sind fertig, $aktiv läuft (oder ist fehlgeschlagen), der Rest kommt noch
function Zeige-Schritt([int]$aktiv, [bool]$fehler = $false) {
    foreach ($i in 0..4) {
        $k = $s.Zeichen[$i]
        if ($i -lt $aktiv) { $k.Background = Farbe '#1E9E5A'; $k.Child.Text = [string][char]0x2713; $k.Child.Foreground = Farbe 'White' }
        elseif ($i -eq $aktiv -and $fehler) { $k.Background = Farbe '#D13438'; $k.Child.Text = '!'; $k.Child.Foreground = Farbe 'White' }
        elseif ($i -eq $aktiv) { $k.Background = Farbe '#1F6FEB'; $k.Child.Text = "$($i + 1)"; $k.Child.Foreground = Farbe 'White' }
        else { $k.Background = Farbe '#E3EAF5'; $k.Child.Text = "$($i + 1)"; $k.Child.Foreground = Farbe '#53627A' }
        $s.Texte[$i].FontWeight = if ($i -eq $aktiv) { 'SemiBold' } else { 'Normal' }
    }
}

function Zeige([string]$meldung, [string]$zusatz, [string]$haupt = '', [string]$neben = '', [bool]$balken = $false) {
    $u.Meldung.Text = $meldung; $u.Zusatz.Text = $zusatz
    $u.Haupt.Content = $haupt; $u.Haupt.Visibility = if ($haupt) { 'Visible' } else { 'Collapsed' }; $u.Haupt.IsEnabled = $true
    $u.Neben.Content = $neben; $u.Neben.Visibility = if ($neben) { 'Visible' } else { 'Collapsed' }
    $u.Balken.Visibility = if ($balken) { 'Visible' } else { 'Collapsed' }
}

function Groesse([double]$b) {
    if ($b -ge 1GB) { return ($b / 1GB).ToString('N1', $de) + ' GB' }
    if ($b -ge 1MB) { return ($b / 1MB).ToString('N0', $de) + ' MB' }
    ([Math]::Ceiling($b / 1KB)).ToString('N0', $de) + ' KB'
}

function Dauer([double]$sek) {
    if ($sek -ge 5400) { return "noch etwa $([Math]::Round($sek / 3600)) Stunden" }
    if ($sek -ge 90) { return "noch etwa $([Math]::Round($sek / 60)) Minuten" }
    'noch etwa eine Minute'
}

function Zeige-Letzte {
    $u.Letzte.Text = 'Kopiert deinen Storage Share und räumt alte Jahre ins Archiv.'
    if (-not (Test-Path -LiteralPath $s.Merker)) { return }
    $t = [datetime]::MinValue
    if (-not [datetime]::TryParseExact([IO.File]::ReadAllText($s.Merker).Trim(), 'yyyy-MM-dd', $de, 'None', [ref]$t)) { return }
    $tage = ((Get-Date).Date - $t).Days
    $u.Letzte.Text = "Letzte Sicherung: $($t.ToString('d. MMMM yyyy', $de))" + $(if ($tage -ge 31) { ' – höchste Zeit für eine neue.' } else { '' })
}

# Dieselbe Erkennung wie in storage-share.ps1: Ordner mit Merkdatei
function Suche-Ssd {
    foreach ($d in [IO.DriveInfo]::GetDrives()) {
        try { if ($d.IsReady -and (Test-Path -LiteralPath (Join-Path $d.Name 'Storage-Share-Kopie\storage-share-kopie.txt'))) { return $d } } catch { }
    }
}

function Wechsle([string]$z) {
    if ($s.Zustand -eq $z) { return }
    $s.Zustand = $z
    switch ($z) {
        'rclone' { Zeige-Schritt 0; Zeige 'Ein Hilfsprogramm fehlt' 'Zum Kopieren wird das kostenlose Programm rclone gebraucht.' 'rclone installieren' }
        'einrichten' { Zeige-Schritt 0; Zeige 'Noch nicht eingerichtet' 'Der Zugang zum Storage Share fehlt auf diesem Laptop. Die Einrichtung fragt Adresse, Benutzer und App-Passwort ab.' 'Einrichtung starten' }
        'ssd' { Zeige-Schritt 0; Zeige 'Bitte steck jetzt die SSD an' 'Sie wird automatisch erkannt. Eine neue SSD musst du einmal vorbereiten.' '' 'Neue SSD vorbereiten' }
        'bereit' {
            Zeige-Schritt 1
            $name = if ($s.Ssd.VolumeLabel) { $s.Ssd.VolumeLabel } else { 'SSD' }
            Zeige 'Alles bereit' "$name ($($s.Ssd.Name.TrimEnd('\'))) ist angesteckt, $(Groesse $s.Ssd.AvailableFreeSpace) sind frei." 'Sicherung starten'
        }
    }
}

# Im Ruhezustand jede Sekunde nachsehen, was als Nächstes fehlt
function Pruefe-Voraussetzungen {
    if (-not (Get-Command rclone -ErrorAction SilentlyContinue)) {
        # frisch installiert: neuen Suchpfad übernehmen
        $env:Path = [Environment]::GetEnvironmentVariable('Path', 'Machine') + ';' + [Environment]::GetEnvironmentVariable('Path', 'User')
        if (-not (Get-Command rclone -ErrorAction SilentlyContinue)) { Wechsle 'rclone'; return }
    }
    $conf = Join-Path $env:APPDATA 'rclone\rclone.conf'
    if (-not (Test-Path -LiteralPath $conf) -or -not (Select-String -LiteralPath $conf -Pattern '^\[storageshare\]' -Quiet)) { Wechsle 'einrichten'; return }
    $s.Ssd = Suche-Ssd
    if ($s.Ssd) { Wechsle 'bereit' } else { Wechsle 'ssd' }
}

function Starte-Kopie {
    # rclone verrät seinen Fortschritt auf Nachfrage, nur auf diesem Rechner und auf einem gerade freien Anschluss
    $l = New-Object Net.Sockets.TcpListener ([Net.IPAddress]::Loopback), 0
    $l.Start(); $s.Port = $l.LocalEndpoint.Port; $l.Stop()
    $env:RCLONE_RC = 'true'; $env:RCLONE_RC_ADDR = "127.0.0.1:$($s.Port)"
    $s.Zeilen = 0; $s.Abgebrochen = $false; $s.Archiviert = 0; $s.Anfrage = $null; $s.Schritt = 1; $s.Zustand = 'laeuft'
    $u.Protokoll.Clear()
    Zeige-Schritt 1
    Zeige 'Dateien werden verglichen ...' 'Beim ersten Mal dauert es länger. Du kannst den Laptop weiter benutzen, lass nur die SSD stecken.' '' 'Abbrechen' $true
    $u.Balken.IsIndeterminate = $true
    $skript = Join-Path $env:SSA_ORDNER 'storage-share.ps1'
    $s.Prozess = Start-Process powershell.exe -ArgumentList "-NoProfile -ExecutionPolicy Bypass -File `"$skript`" -Aktion Kopie" `
        -NoNewWindow -PassThru -RedirectStandardOutput $s.Aus -RedirectStandardError $s.Err
    [void]$s.Prozess.Handle   # sonst kennt PowerShell 5.1 später den ExitCode nicht
}

function Lies-Datei([string]$pfad) {
    if (-not (Test-Path -LiteralPath $pfad)) { return '' }
    $f = New-Object IO.FileStream $pfad, 'Open', 'Read', 'ReadWrite'
    try { (New-Object IO.StreamReader $f, ([Text.UTF8Encoding]::new($false))).ReadToEnd() } finally { $f.Dispose() }
}

function Lies-Ausgabe {
    $text = Lies-Datei $s.Aus
    $zeilen = @($text -split "\r?\n")
    # die letzte Zeile ist vielleicht noch nicht fertig geschrieben
    $bis = if ($s.Prozess.HasExited) { $zeilen.Count } else { $zeilen.Count - 1 }
    for (; $s.Zeilen -lt $bis; $s.Zeilen++) {
        $z = $zeilen[$s.Zeilen]
        if ($z -match 'ETA' -or $z.Trim() -eq '') { continue }   # Fortschritt von rclone steht schon im Balken
        $u.Protokoll.AppendText("$($z.TrimEnd())`r`n"); $u.Protokoll.ScrollToEnd()
        if ($z.StartsWith('2/3')) {
            $s.Schritt = 2; Zeige-Schritt 2; $u.Balken.IsIndeterminate = $true
            $u.Meldung.Text = 'Kopie wird geprüft ...'; $u.Zusatz.Text = 'Stimmt alles mit dem Storage Share überein?'
        } elseif ($z.StartsWith('3/3')) {
            $s.Schritt = 3; Zeige-Schritt 3
            $u.Meldung.Text = 'Archiv wird aufgeräumt ...'; $u.Zusatz.Text = 'Abgelaufene Jahresordner wandern ins Archiv.'
        } elseif ($z -match '^  \S.*  ->  ') { $s.Archiviert++ }
    }
}

function Frage-Fortschritt {
    if ($s.Schritt -ne 1) { return }
    if ($s.Anfrage) {
        if (-not $s.Anfrage.IsCompleted) { return }
        $a = $s.Anfrage; $s.Anfrage = $null
        if ($a.Status -eq 'RanToCompletion') {
            try {
                $st = $a.Result.Content.ReadAsStringAsync().Result | ConvertFrom-Json
                if ($st.totalBytes -gt 0) {
                    $u.Balken.IsIndeterminate = $false
                    $u.Balken.Value = 100 * $st.bytes / $st.totalBytes
                    $u.Meldung.Text = "$($st.transfers) von $($st.totalTransfers) Dateien kopiert"
                    $u.Zusatz.Text = "$(Groesse $st.bytes) von $(Groesse $st.totalBytes)" + $(if ($st.eta) { ", $(Dauer $st.eta)" } else { '' })
                }
            } catch { }   # nur Anzeige, die Kopie läuft davon unabhängig
        }
    }
    $s.Anfrage = $web.PostAsync("http://127.0.0.1:$($s.Port)/core/stats", (New-Object Net.Http.StringContent '{}', ([Text.Encoding]::UTF8), 'application/json'))
}

function Beende-Kopie {
    $s.Prozess.WaitForExit()
    Lies-Ausgabe
    $fehlerText = (Lies-Datei $s.Err).Trim()
    if ($fehlerText) { $u.Protokoll.AppendText("$fehlerText`r`n"); $u.Protokoll.ScrollToEnd() }
    $env:RCLONE_RC = $null; $env:RCLONE_RC_ADDR = $null
    $code = $s.Prozess.ExitCode; $s.Prozess = $null
    if ($code -ne 0) {
        # halb kopierte Dateien von rclone wegräumen, sonst stolpert der nächste Lauf darüber
        Get-ChildItem -LiteralPath (Join-Path $s.Ssd.Name 'Storage-Share-Kopie\Aktuell') -Recurse -File -Filter '*.partial' -ErrorAction SilentlyContinue |
            Where-Object { $_.Name -match '\.[0-9a-f]{8}\.partial$' } | Remove-Item -Force -ErrorAction SilentlyContinue
    }
    if ($s.Abgebrochen) {
        $s.Zustand = 'fehler'; Zeige-Schritt $s.Schritt $true
        Zeige 'Abgebrochen' 'Es ist nichts verloren. Beim nächsten Start geht es dort weiter.' 'Noch einmal starten' 'Schließen'
    } elseif ($code -ne 0) {
        $s.Zustand = 'fehler'; Zeige-Schritt $s.Schritt $true
        $grund = [regex]::Matches($u.Protokoll.Text, '(?m)^FEHLER: (.+?)\r?$')
        $grund = if ($grund.Count) { $grund[$grund.Count - 1].Groups[1].Value } else { 'Unbekannter Fehler, siehe Einzelheiten.' }
        Zeige 'Das hat nicht geklappt' $grund 'Noch einmal starten' 'Schließen'
        $u.Details.IsExpanded = $true
    } else {
        $s.Zustand = 'fertig'; Zeige-Schritt 4
        [void](New-Item -ItemType Directory -Force -Path (Split-Path $s.Merker))
        [IO.File]::WriteAllText($s.Merker, (Get-Date).ToString('yyyy-MM-dd'))
        Zeige-Letzte
        $archiv = switch ($s.Archiviert) { 0 { 'Zum Archivieren gab es nichts.' } 1 { 'Ein Jahresordner ist ins Archiv gewandert.' } default { "$($s.Archiviert) Jahresordner sind ins Archiv gewandert." } }
        if ($u.Protokoll.Text -match 'gibt es im Archiv schon') { $archiv += ' Einige Dateien gab es dort schon, siehe Einzelheiten.'; $u.Details.IsExpanded = $true }
        Zeige 'Die Sicherung ist fertig und geprüft' "$archiv Jetzt noch die SSD auswerfen und abstecken." 'SSD auswerfen' 'Schließen'
    }
}

function Wirf-Aus {
    $lw = $s.Ssd.Name.TrimEnd('\')
    $u.Haupt.IsEnabled = $false
    try {
        $v = (New-Object -ComObject Shell.Application).Namespace(17).ParseName($lw)
        if ($v) { $v.InvokeVerb('Eject') }
    } catch { }
    $s.Zustand = 'auswerfen'; $s.Bis = (Get-Date).AddSeconds(8)
    $u.Zusatz.Text = "$lw wird ausgeworfen ..."
}

function Pruefe-Auswerfen {
    if (-not (Test-Path -LiteralPath $s.Ssd.Name)) {
        $s.Zustand = 'ende'; Zeige-Schritt 5
        Zeige 'Du kannst die SSD jetzt abstecken' 'Alles erledigt. Bis zum nächsten Monat!' 'Schließen'
    } elseif ((Get-Date) -gt $s.Bis) {
        $s.Zustand = 'fertig'
        Zeige 'Bitte wirf die SSD von Hand aus' 'Schließe offene Fenster der SSD. Klick dann unten rechts in der Taskleiste auf das USB-Symbol („Hardware sicher entfernen“) und wähle die SSD.' 'Noch einmal versuchen' 'Schließen'
    }
}

function Starte-Einrichtung { Start-Process -FilePath (Join-Path $env:SSA_ORDNER '1-Einrichten.cmd') }

$u.Haupt.Add_Click({
    switch ($s.Zustand) {
        'rclone' { Start-Process cmd.exe -ArgumentList '/c winget install --id Rclone.Rclone -e & pause' }
        'einrichten' { Starte-Einrichtung }
        'bereit' { Starte-Kopie }
        'fehler' { $s.Zustand = ''; Pruefe-Voraussetzungen; if ($s.Zustand -eq 'bereit') { Starte-Kopie } }
        'fertig' { Wirf-Aus }
        'ende' { $fenster.Close() }
    }
})
$u.Neben.Add_Click({
    switch ($s.Zustand) {
        'ssd' { Starte-Einrichtung }
        'laeuft' { $s.Abgebrochen = $true; & taskkill.exe /PID $s.Prozess.Id /T /F | Out-Null }
        default { $fenster.Close() }
    }
})
$fenster.Add_Closing({
    param($sender, $e)
    if ($s.Zustand -ne 'laeuft') { return }
    $a = [Windows.MessageBox]::Show($fenster, 'Die Sicherung läuft noch. Wirklich abbrechen?', 'SSD-Assistent', 'YesNo', 'Question')
    if ($a -ne 'Yes') { $e.Cancel = $true; return }
    if ($s.Prozess -and -not $s.Prozess.HasExited) { & taskkill.exe /PID $s.Prozess.Id /T /F | Out-Null }
})

$uhr = New-Object Windows.Threading.DispatcherTimer
$uhr.Interval = [TimeSpan]::FromMilliseconds(500)
$uhr.Add_Tick({
    try {
        switch ($s.Zustand) {
            'laeuft' { if ($s.Prozess.HasExited) { Beende-Kopie } else { Lies-Ausgabe; Frage-Fortschritt } }
            'auswerfen' { Pruefe-Auswerfen }
            { $_ -in '', 'rclone', 'einrichten', 'ssd', 'bereit' } { Pruefe-Voraussetzungen }
        }
    } catch { $u.Protokoll.AppendText("$($_.Exception.Message)`r`n") }
    if ($env:SSA_TEST) { . $env:SSA_TEST }   # nur für den automatischen Test (tests/windows)
})

Zeige-Letzte
Pruefe-Voraussetzungen
$uhr.Start()
[void]$fenster.ShowDialog()
$uhr.Stop()
