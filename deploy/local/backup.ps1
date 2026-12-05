<#
.SYNOPSIS
  Encrypted backups of the database and uploaded files. The backup service also
  makes one every day while the stack is running.

.EXAMPLE
  ./backup.ps1                      # back up now
  ./backup.ps1 -Verify              # test-restore the newest backup into a scratch database
  ./backup.ps1 -List                # show the backups
  ./backup.ps1 -Restore <file>      # REPLACE the current data with that backup
#>
param(
  [switch]$Verify,
  [switch]$List,
  [string]$Restore
)

$ErrorActionPreference = 'Stop'
Set-Location $PSScriptRoot

function Invoke-Compose {
  $previous = $ErrorActionPreference
  $ErrorActionPreference = 'Continue'
  & docker compose @args
  $code = $LASTEXITCODE
  $ErrorActionPreference = $previous
  if ($code -ne 0) { throw "docker compose $($args -join ' ') failed (exit $code)." }
}

$line = Select-String -Path .env -Pattern '^BACKUP_DIR=' | Select-Object -First 1
$folder = if ($line) { ($line.Line -split '=', 2)[1] } else { Join-Path $PSScriptRoot 'backups' }

if ($List) {
  Get-ChildItem $folder -Filter 'margin-*.tar.gpg' | Sort-Object Name -Descending |
    Select-Object Name, Length, LastWriteTime | Format-Table -AutoSize
  return
}

Invoke-Compose up -d db

if ($Restore) {
  Write-Host "This REPLACES the current database and uploaded files with $Restore." -ForegroundColor Yellow
  if ((Read-Host 'Type RESTORE to continue') -ne 'RESTORE') { Write-Host 'Nothing changed.'; return }
  Write-Host 'Backing up the current state first ...'
  Invoke-Compose run --rm --build backup now
  Invoke-Compose stop app worker scheduler backup
  Invoke-Compose run --rm --build --user root -v margin_app-files:/restore-files -e RESTORE_FILES_DIR=/restore-files backup restore $Restore
  # The application image runs as www-data (uid 33).
  Invoke-Compose run --rm --no-deps --user root --entrypoint chown app -R www-data:www-data /var/www/html/storage/app/private
  Write-Host 'Restored. Run ./start.ps1 (or ./start.ps1 -LocalOnly) to start the application again.' -ForegroundColor Green
} elseif ($Verify) {
  Invoke-Compose run --rm --build backup verify
} else {
  Invoke-Compose run --rm --build backup now
  Write-Host "Backups are in $folder"
}
