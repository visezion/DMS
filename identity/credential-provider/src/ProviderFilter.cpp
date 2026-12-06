#include "ProviderFilter.h"

#include "Clsid.h"
#include "Dll.h"
#include "DomainJoin.h"
#include "FilterRules.h"
#include "TileConfig.h"

#define DMS_GUARD_BEGIN try {
#define DMS_GUARD_END(failure) } catch (...) { return (failure); }

namespace dms {

DmsProviderFilter::DmsProviderFilter() { DllAddObject(); }

DmsProviderFilter::~DmsProviderFilter() { DllReleaseObject(); }

ULONG DmsProviderFilter::AddRef() { return static_cast<ULONG>(InterlockedIncrement(&refs_)); }

ULONG DmsProviderFilter::Release() {
    LONG n = InterlockedDecrement(&refs_);
    if (n == 0) delete this;
    return static_cast<ULONG>(n);
}

HRESULT DmsProviderFilter::QueryInterface(REFIID riid, void** ppv) {
    if (!ppv) return E_POINTER;
    *ppv = nullptr;
    if (IsEqualIID(riid, IID_IUnknown) || IsEqualIID(riid, __uuidof(ICredentialProviderFilter))) {
        *ppv = static_cast<ICredentialProviderFilter*>(this);
        AddRef();
        return S_OK;
    }
    return E_NOINTERFACE;
}

HRESULT DmsProviderFilter::Filter(CREDENTIAL_PROVIDER_USAGE_SCENARIO cpus, DWORD, GUID* rgclsidProviders, BOOL* rgbAllow, DWORD cProviders) {
    DMS_GUARD_BEGIN
    if (!rgclsidProviders || !rgbAllow) return E_POINTER;
    // Cheap checks first: no config read for CredUI, remote sessions or Safe Mode. A missing or unreadable config means universityOnly == false.
    const bool remote = GetSystemMetrics(SM_REMOTESESSION) != 0;
    const bool safeMode = GetSystemMetrics(SM_CLEANBOOT) != 0;
    // On a workgroup computer our tile is not shown (see DmsProvider::SetUsageScenario), so hiding the others would leave the screen empty.
    const bool universityOnly = (IsFilteredUsage(cpus) && !remote && !safeMode) ? LoadTileTexts().universityOnly && IsDomainJoined() : false;
    ComputeFilterAllow(cpus, remote, safeMode, universityOnly, rgclsidProviders, cProviders, CLSID_DmsCredentialProvider, rgbAllow);
    return S_OK;
    DMS_GUARD_END(E_FAIL)
}

HRESULT DmsProviderFilter::UpdateRemoteCredential(const CREDENTIAL_PROVIDER_CREDENTIAL_SERIALIZATION*, CREDENTIAL_PROVIDER_CREDENTIAL_SERIALIZATION*) {
    return E_NOTIMPL;
}

}  // namespace dms
