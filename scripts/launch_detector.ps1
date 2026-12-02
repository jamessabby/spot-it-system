# S.P.O.T.-IT - start one detector (main.py) in the background, hidden.
# Called by auth/detector_process.php when an admin switches "Detector" on in
# Room Cameras (local mode only). Writes the new process id to -PidFile.
#
# Why it is launched this way:
#  - Through ShellExecute (Start-Process WITHOUT -Redirect*), so the detector
#    inherits NO handles from Apache. With handle inheritance it would hold
#    Apache's port-80 socket open (Apache could not restart while a detector
#    runs) and the web request would wait for the detector to exit.
#  - Output goes to logs\detector_<KEY>.log via cmd's own redirection.
#  - The environment (SPOTIT_DEPLOY, API_URL, API_KEY, SPOTIT_CAMERA, ...) is
#    inherited from the PHP caller, so the API key never appears on a command
#    line where other users could read it from the process list.
# The process id written is cmd.exe's; stopping uses taskkill /T (whole tree).
param(
  [Parameter(Mandatory = $true)][ValidatePattern('^[A-Z0-9_]{1,32}$')][string]$Room,
  [Parameter(Mandatory = $true)][ValidatePattern('^[A-Z0-9_]{1,40}$')][string]$Key,
  [Parameter(Mandatory = $true)][string]$Root,
  [Parameter(Mandatory = $true)][string]$PidFile,
  [string]$Python = 'py'
)
$ErrorActionPreference = 'Stop'
try {
  $py = if ([IO.Path]::GetFileNameWithoutExtension($Python) -ieq 'py') { "`"$Python`" -3" } else { "`"$Python`"" }
  # cmd /c "<line>": cmd strips the outer pair of quotes, keeping the inner ones.
  $line = "$py detector\main.py $Room 1>logs\detector_$Key.log 2>&1"
  $p = Start-Process -FilePath "$env:SystemRoot\System32\cmd.exe" -ArgumentList "/d /c `"$line`"" `
         -WorkingDirectory $Root -WindowStyle Hidden -PassThru
  Set-Content -Path $PidFile -Value $p.Id -Encoding ascii
} catch {
  # Errors go through the same file (PHP gives this script no pipes).
  Set-Content -Path $PidFile -Value ('ERR ' + $_.Exception.Message) -Encoding ascii
}
