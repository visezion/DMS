#pragma once
// The single place where the provider's COM class id lives.
// If this value changes, change it in register.reg / unregister.reg / the PowerShell scripts and in identity-manifest.json
// (identity/package.ps1 reads it from this file).
//
// {7D0A5F3E-3C1B-4B5F-9E2A-6D1C8B4A2F10}
#include <guiddef.h>

// {7D0A5F3E-3C1B-4B5F-9E2A-6D1C8B4A2F10}
static const GUID CLSID_DmsCredentialProvider =
    { 0x7d0a5f3e, 0x3c1b, 0x4b5f, { 0x9e, 0x2a, 0x6d, 0x1c, 0x8b, 0x4a, 0x2f, 0x10 } };

#define DMS_CLSID_STRING L"{7D0A5F3E-3C1B-4B5F-9E2A-6D1C8B4A2F10}"
#define DMS_PROVIDER_NAME L"DMS Credential Provider"
#define DMS_PIPE_NAME L"\\\\.\\pipe\\DmsLogon.v1"
