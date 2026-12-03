#pragma once
// The single place where the provider's and the filter's COM class ids live.
// If this value changes, change it in register.reg / unregister.reg / the PowerShell scripts and in identity-manifest.json
// (identity/package.ps1 reads it from this file).
//
// {7D0A5F3E-3C1B-4B5F-9E2A-6D1C8B4A2F10}
#include <guiddef.h>

// {7D0A5F3E-3C1B-4B5F-9E2A-6D1C8B4A2F10}
static const GUID CLSID_DmsCredentialProvider =
    { 0x7d0a5f3e, 0x3c1b, 0x4b5f, { 0x9e, 0x2a, 0x6d, 0x1c, 0x8b, 0x4a, 0x2f, 0x10 } };

#define DMS_CLSID_STRING L"{7D0A5F3E-3C1B-4B5F-9E2A-6D1C8B4A2F10}"

// The credential provider FILTER (university_only mode) is a separate COM class in the same DLL.
// {E2BE36B5-6890-4C18-942E-6A6E58BA606F}
static const GUID CLSID_DmsCredentialFilter =
    { 0xe2be36b5, 0x6890, 0x4c18, { 0x94, 0x2e, 0x6a, 0x6e, 0x58, 0xba, 0x60, 0x6f } };

#define DMS_FILTER_CLSID_STRING L"{E2BE36B5-6890-4C18-942E-6A6E58BA606F}"
#define DMS_FILTER_NAME L"DMS Credential Provider Filter"
#define DMS_PROVIDER_NAME L"DMS Credential Provider"
#define DMS_PIPE_NAME L"\\\\.\\pipe\\DmsLogon.v1"
