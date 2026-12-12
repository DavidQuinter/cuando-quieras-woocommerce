$ErrorActionPreference = 'Stop'
$pluginDirectory = 'cuando-quieras-woocommerce'
$archive = Join-Path $PSScriptRoot 'cuando-quieras-woocommerce.zip'

& tar.exe -a -cf $archive -C $PSScriptRoot $pluginDirectory
if ($LASTEXITCODE -ne 0) { throw 'No se pudo crear el ZIP del plugin.' }

& tar.exe -tf $archive
if ($LASTEXITCODE -ne 0) { throw 'El ZIP del plugin no pudo leerse.' }
