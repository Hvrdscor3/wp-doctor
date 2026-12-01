# Publica una versión nueva de WP Doctor en GitHub.
# Uso: .\release.ps1 "Notas de la versión"
# Lee la versión del encabezado de wp-doctor.php, arma dist\wp-doctor.zip (carpeta wp-doctor/ con "/")
# y crea el release vX.Y.Z con ese zip. Los sitios lo verán en Plugins en menos de 12 h
# (o al momento con Escritorio → Actualizaciones → "Comprobar de nuevo").
param([string]$Notes = "")
$ErrorActionPreference = 'Stop'
Set-Location $PSScriptRoot

$src = Get-Content "wp-doctor.php" -Raw
if ($src -notmatch '(?m)^\s*\*\s*Version:\s*([0-9.]+)') { throw "No encontré 'Version:' en wp-doctor.php" }
$ver = $Matches[1]
$tag = "v$ver"

if (git tag --list $tag) { throw "Ya existe $tag. Sube el número de 'Version:' en wp-doctor.php." }
if (git status --porcelain) { throw "Hay cambios sin commit. Haz commit antes de publicar." }

New-Item -ItemType Directory -Force dist | Out-Null
$zip = Join-Path $PSScriptRoot "dist\wp-doctor.zip"
if (Test-Path $zip) { Remove-Item $zip -Confirm:$false }
Add-Type -AssemblyName System.IO.Compression, System.IO.Compression.FileSystem
$z = [IO.Compression.ZipFile]::Open($zip, 'Create')
[void][IO.Compression.ZipFileExtensions]::CreateEntryFromFile($z, (Join-Path $PSScriptRoot "wp-doctor.php"), "wp-doctor/wp-doctor.php")
$z.Dispose()

git push origin HEAD
if (-not $Notes) { $Notes = "WP Doctor $ver" }
gh release create $tag $zip --title "WP Doctor $ver" --notes $Notes
Write-Host "Publicado $tag"
