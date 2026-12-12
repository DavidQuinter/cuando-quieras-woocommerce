$ErrorActionPreference = 'Stop'
$pluginDirectory = 'cuando-quieras-woocommerce'
$archive = Join-Path $PSScriptRoot 'cuando-quieras-woocommerce.zip'

& tar.exe -a -cf $archive -C $PSScriptRoot $pluginDirectory
if ($LASTEXITCODE -ne 0) { throw 'No se pudo crear el ZIP del plugin.' }

& tar.exe -tf $archive
if ($LASTEXITCODE -ne 0) { throw 'El ZIP del plugin no pudo leerse.' }

# El dashboard ofrece el ZIP en "Conectar WooCommerce".
$downloads = Join-Path $PSScriptRoot '..\cuando_quieras\public\downloads'
if (Test-Path (Join-Path $PSScriptRoot '..\cuando_quieras')) {
  New-Item -ItemType Directory -Force $downloads | Out-Null
  Copy-Item $archive (Join-Path $downloads 'cuando-quieras-woocommerce.zip') -Force
  Write-Output "ZIP copiado al dashboard: $downloads"
}
