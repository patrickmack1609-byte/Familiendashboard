# Läuft im SSD-Assistenten bei jedem Takt mit (SSA_TEST): Bilder aller Zustände speichern und die Knöpfe drücken.
if (-not $global:gesehen) { $global:gesehen = @{}; $global:beginn = Get-Date }
$name = "$($s.Zustand)-$($s.Schritt)"
if ($s.Zustand -eq 'laeuft' -and $u.Meldung.Text -match 'von') { $name = 'laeuft-fortschritt' }
if (-not $gesehen[$name]) {
    $gesehen[$name] = $true
    $fenster.UpdateLayout()
    $c = $fenster.Content
    $bild = New-Object Windows.Media.Imaging.RenderTargetBitmap ([int]($c.ActualWidth * 2)), ([int]($c.ActualHeight * 2)), 192, 192, ([Windows.Media.PixelFormats]::Pbgra32)
    $bild.Render($c)
    $png = New-Object Windows.Media.Imaging.PngBitmapEncoder
    $png.Frames.Add([Windows.Media.Imaging.BitmapFrame]::Create($bild))
    $f = [IO.File]::Create((Join-Path $env:SSA_BILDER ("{0:d2}-$name.png" -f $gesehen.Count))); $png.Save($f); $f.Dispose()
    [IO.File]::AppendAllText((Join-Path $env:SSA_BILDER 'verlauf.txt'), "$name | $($u.Meldung.Text) | $($u.Zusatz.Text)`r`n")
    $klick = New-Object Windows.RoutedEventArgs ([Windows.Controls.Primitives.ButtonBase]::ClickEvent)
    if ($s.Zustand -eq 'ssd') { & subst.exe S: $env:SSA_SSD }
    elseif ($s.Zustand -eq 'bereit') { $u.Haupt.RaiseEvent($klick) }
    elseif ($name -eq 'laeuft-fortschritt' -and $env:SSA_ABBRUCH) { $u.Neben.RaiseEvent($klick) }
    elseif ($s.Zustand -in 'fertig', 'fehler') {
        [IO.File]::WriteAllText((Join-Path $env:SSA_BILDER 'protokoll.txt'), $u.Protokoll.Text)
        if ($s.Zustand -eq 'fertig' -and -not $gesehen['aus']) { $gesehen['aus'] = $true; & subst.exe S: /D; $u.Haupt.RaiseEvent($klick) } else { $fenster.Close() }
    } elseif ($s.Zustand -eq 'ende') { $u.Haupt.RaiseEvent($klick) }
}
if (((Get-Date) - $beginn).TotalSeconds -gt 100) { $s.Zustand = 'zeit'; $fenster.Close() }
