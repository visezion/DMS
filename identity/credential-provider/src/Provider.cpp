#include "Provider.h"

#include <new>

#include "Dll.h"
#include "DomainJoin.h"
#include "FilterRules.h"

#define DMS_GUARD_BEGIN try {
#define DMS_GUARD_END(failure) } catch (...) { return (failure); }

namespace dms {

DmsProvider::DmsProvider() { DllAddObject(); }

DmsProvider::~DmsProvider() {
    if (credential_) credential_->Release();
    if (events_) events_->Release();
    if (users_) users_->Release();
    DllReleaseObject();
}

ULONG DmsProvider::AddRef() { return static_cast<ULONG>(InterlockedIncrement(&refs_)); }

ULONG DmsProvider::Release() {
    LONG n = InterlockedDecrement(&refs_);
    if (n == 0) delete this;
    return static_cast<ULONG>(n);
}

HRESULT DmsProvider::QueryInterface(REFIID riid, void** ppv) {
    if (!ppv) return E_POINTER;
    *ppv = nullptr;
    // ICredentialProvider plus ICredentialProviderSetUserArray (V2 provider; the filter is a separate class, see ProviderFilter.h).
    if (IsEqualIID(riid, IID_IUnknown) || IsEqualIID(riid, __uuidof(ICredentialProvider))) {
        *ppv = static_cast<ICredentialProvider*>(this);
        AddRef();
        return S_OK;
    }
    if (IsEqualIID(riid, __uuidof(ICredentialProviderSetUserArray))) {
        *ppv = static_cast<ICredentialProviderSetUserArray*>(this);
        AddRef();
        return S_OK;
    }
    return E_NOINTERFACE;
}

HRESULT DmsProvider::SetUsageScenario(CREDENTIAL_PROVIDER_USAGE_SCENARIO cpus, DWORD) {
    DMS_GUARD_BEGIN
    switch (cpus) {
        case CPUS_LOGON: scenario_ = Scenario::Logon; break;
        case CPUS_UNLOCK_WORKSTATION: scenario_ = Scenario::Unlock; break;
        case CPUS_CHANGE_PASSWORD: scenario_ = Scenario::ChangePassword; break;
        default: return E_NOTIMPL;  // CredUI and anything else: not in v1
    }
    if (credential_) { credential_->Release(); credential_ = nullptr; }
    // A workgroup computer has no domain to sign in to: offer no tile, so Windows shows its normal sign-in screen.
    if (!IsDomainJoined()) return E_NOTIMPL;
    TileTexts texts = LoadTileTexts();
    universityOnly_ = texts.universityOnly;
    credential_ = new (std::nothrow) DmsCredential(scenario_, texts);
    return credential_ ? S_OK : E_OUTOFMEMORY;
    DMS_GUARD_END(E_FAIL)
}

HRESULT DmsProvider::SetUserArray(ICredentialProviderUserArray* users) {
    DMS_GUARD_BEGIN
    if (users_) { users_->Release(); users_ = nullptr; }
    users_ = users;
    if (users_) users_->AddRef();
    return S_OK;
    DMS_GUARD_END(E_FAIL)
}

HRESULT DmsProvider::SetSerialization(const CREDENTIAL_PROVIDER_CREDENTIAL_SERIALIZATION*) {
    return E_NOTIMPL;
}

HRESULT DmsProvider::Advise(ICredentialProviderEvents* pcpe, UINT_PTR) {
    DMS_GUARD_BEGIN
    if (events_) { events_->Release(); events_ = nullptr; }
    events_ = pcpe;
    if (events_) events_->AddRef();
    return S_OK;
    DMS_GUARD_END(E_FAIL)
}

HRESULT DmsProvider::UnAdvise() {
    DMS_GUARD_BEGIN
    if (events_) { events_->Release(); events_ = nullptr; }
    return S_OK;
    DMS_GUARD_END(E_FAIL)
}

HRESULT DmsProvider::GetFieldDescriptorCount(DWORD* pdwCount) {
    if (!pdwCount) return E_POINTER;
    *pdwCount = FID_COUNT;
    return S_OK;
}

HRESULT DmsProvider::GetFieldDescriptorAt(DWORD dwIndex, CREDENTIAL_PROVIDER_FIELD_DESCRIPTOR** ppcpfd) {
    DMS_GUARD_BEGIN
    return AllocFieldDescriptor(dwIndex, ppcpfd);
    DMS_GUARD_END(E_FAIL)
}

HRESULT DmsProvider::GetCredentialCount(DWORD* pdwCount, DWORD* pdwDefault, BOOL* pbAutoLogonWithDefault) {
    if (!pdwCount || !pdwDefault || !pbAutoLogonWithDefault) return E_POINTER;
    *pdwCount = credential_ ? 1 : 0;
    *pdwDefault = DefaultCredentialIndex(credential_ != nullptr, universityOnly_);
    *pbAutoLogonWithDefault = FALSE;
    return S_OK;
}

HRESULT DmsProvider::GetCredentialAt(DWORD dwIndex, ICredentialProviderCredential** ppcpc) {
    DMS_GUARD_BEGIN
    if (!ppcpc) return E_POINTER;
    *ppcpc = nullptr;
    if (dwIndex != 0 || !credential_) return E_INVALIDARG;
    return credential_->QueryInterface(__uuidof(ICredentialProviderCredential), reinterpret_cast<void**>(ppcpc));
    DMS_GUARD_END(E_FAIL)
}

}  // namespace dms
