param(
  [string]$PrinterName = 'POS58 Printer',
  [string]$Url         = 'https://restrogrow.com/main/views/dashboard.php',
  [string]$ShortcutDir = [Environment]::GetFolderPath('Desktop'),
  [switch]$NoPrinterChange
)

# RestroGrow - one-time setup on a counter PC so tickets print with no clicks.
#
# For a printer a website cannot reach: a USB printer-class device such as a POS58 gets a USB001
# port from Windows and never a COM port, so Web Serial has nothing to open and the browser print
# dialog is the only route to paper. A web page cannot skip that dialog - no site can - but Chrome
# can, if it is started with --kiosk-printing. Then print() goes straight to the default printer.
#
# This does the three things that takes:
#   1. finds Chrome
#   2. makes the thermal printer the Windows default, and stops Windows moving it back
#   3. puts a shortcut on the desktop that starts Chrome with the flag
#
# Then tick "Print without the preview window" in Settings > Printer, and a ticket goes to paper
# with nothing to click at all.
#
# Run once in PowerShell on the counter PC. Safe to run again.
#   powershell -ExecutionPolicy Bypass -File setup_counter_printing.ps1
#   powershell -ExecutionPolicy Bypass -File setup_counter_printing.ps1 -PrinterName "XP-80C"

Write-Host ''
Write-Host '--- 1. Finding Chrome ---'
$chrome = @(
  "$env:ProgramFiles\Google\Chrome\Application\chrome.exe",
  "${env:ProgramFiles(x86)}\Google\Chrome\Application\chrome.exe",
  "$env:LOCALAPPDATA\Google\Chrome\Application\chrome.exe"
) | Where-Object { Test-Path $_ } | Select-Object -First 1

if (-not $chrome) {
  Write-Host '  Chrome not found. Install Chrome first.' -ForegroundColor Red
  return
}
Write-Host "  $chrome"

Write-Host ''
Write-Host '--- 2. Making the printer the Windows default ---'
$p = Get-CimInstance Win32_Printer | Where-Object { $_.Name -eq $PrinterName }
if (-not $p) {
  Write-Host "  Printer '$PrinterName' not found. Printers on this PC:" -ForegroundColor Yellow
  Get-CimInstance Win32_Printer | ForEach-Object { Write-Host ('    ' + $_.Name) }
  Write-Host '  Run again with:  -PrinterName "exact name from the list"' -ForegroundColor Yellow
  return
}
if ($NoPrinterChange) {
  Write-Host "  (skipped: would set '$PrinterName' as default)"
} else {
  Invoke-CimMethod -InputObject $p -MethodName SetDefaultPrinter | Out-Null
  # Windows keeps moving the default to "whatever printed last" unless this is turned off
  Set-ItemProperty 'HKCU:\SOFTWARE\Microsoft\Windows NT\CurrentVersion\Windows' -Name LegacyDefaultPrinterMode -Value 1 -Type DWord -Force
  Write-Host "  Default is now '$PrinterName', and Windows will stop moving it."
}

Write-Host ''
Write-Host '--- 3. Desktop shortcut that prints without asking ---'
$lnk = Join-Path $ShortcutDir 'RestroGrow POS.lnk'
$ws  = New-Object -ComObject WScript.Shell
$sc  = $ws.CreateShortcut($lnk)
$sc.TargetPath     = $chrome
$sc.Arguments      = "--kiosk-printing $Url"
$sc.IconLocation   = $chrome
$sc.Description    = 'RestroGrow POS - prints without the print dialog'
$sc.Save()
Write-Host "  Created: $lnk"

Write-Host ''
Write-Host '--- Done ---' -ForegroundColor Green
Write-Host '  1. Close Chrome COMPLETELY (every window, check the tray).'
Write-Host '  2. Open RestroGrow only from the new "RestroGrow POS" shortcut.'
Write-Host '  3. In the dashboard: Settings, then Printer, then tick'
Write-Host '     "Print without the preview window".'
