# Signs DMS's own agent files with the DMS code-signing certificate (Windows build host) and verifies every signature.
#
# The certificate and its private key arrive on STANDARD INPUT, never as arguments and never as a file:
#   line 1: the one-time password of the PKCS#12
#   line 2: the PKCS#12, base64
# The key is loaded in memory (ephemeral key set), so nothing unencrypted is written to disk and nothing is left in a key store.
# Exit code 0 only when every file carries a signature of this certificate that verifies (hash intact).
param(
  [Parameter(Mandatory = $true)][string]$ListFile,
  [Parameter(Mandatory = $false)][string]$TimestampServer = ""
)

$ErrorActionPreference = "Stop"

$password = [Console]::In.ReadLine()
$pfxBase64 = [Console]::In.ReadLine()
if ([string]::IsNullOrWhiteSpace($password) -or [string]::IsNullOrWhiteSpace($pfxBase64)) {
  throw "The certificate was not received on standard input."
}

$pfxBytes = [Convert]::FromBase64String($pfxBase64)
$flags = [System.Security.Cryptography.X509Certificates.X509KeyStorageFlags]::EphemeralKeySet
$certificate = New-Object System.Security.Cryptography.X509Certificates.X509Certificate2 -ArgumentList @($pfxBytes, $password, $flags)
if (-not $certificate.HasPrivateKey) {
  throw "The certificate has no private key."
}

$files = @(Get-Content -LiteralPath $ListFile | Where-Object { -not [string]::IsNullOrWhiteSpace($_) })
if ($files.Count -eq 0) {
  throw "There are no files to sign."
}

foreach ($file in $files) {
  $signArgs = @{ FilePath = $file; Certificate = $certificate; HashAlgorithm = "SHA256" }
  if (-not [string]::IsNullOrWhiteSpace($TimestampServer)) { $signArgs["TimestampServer"] = $TimestampServer }
  $result = Set-AuthenticodeSignature @signArgs
  if ($null -eq $result.SignerCertificate) {
    throw "Signing failed for ${file}: $($result.StatusMessage)"
  }
}

# Verify. A self-signed certificate that is not (yet) trusted on the build host reports UnknownError ("root certificate which is not
# trusted"); that is expected here and is accepted ONLY with this certificate's thumbprint. A broken hash, a missing signature or
# another signer fails the build.
foreach ($file in $files) {
  $check = Get-AuthenticodeSignature -LiteralPath $file
  if ($null -eq $check.SignerCertificate -or $check.SignerCertificate.Thumbprint -ne $certificate.Thumbprint) {
    throw "Signature check failed for ${file}: the file is not signed by the DMS code-signing certificate."
  }
  $trustOk = ($check.Status -eq "Valid") -or ($check.Status -eq "UnknownError" -and $check.StatusMessage -match "not trusted")
  if (-not $trustOk) {
    throw "Signature check failed for ${file}: $($check.Status) $($check.StatusMessage)"
  }
}

Write-Output ("Signed " + $files.Count + " file(s) with " + $certificate.Thumbprint)
$certificate.Dispose()
