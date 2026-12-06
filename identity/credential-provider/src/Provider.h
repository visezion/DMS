#pragma once
#include <windows.h>
#include <credentialprovider.h>

#include "Credential.h"

namespace dms {

// ICredentialProvider: one tile, for CPUS_LOGON, CPUS_UNLOCK_WORKSTATION and CPUS_CHANGE_PASSWORD. It does not enumerate or wrap other
// providers; hiding them (university_only) is the job of the separate DmsProviderFilter class.
class DmsProvider final : public ICredentialProvider, public ICredentialProviderSetUserArray {
public:
    DmsProvider();

    IFACEMETHODIMP_(ULONG) AddRef() override;
    IFACEMETHODIMP_(ULONG) Release() override;
    IFACEMETHODIMP QueryInterface(REFIID riid, void** ppv) override;

    IFACEMETHODIMP SetUsageScenario(CREDENTIAL_PROVIDER_USAGE_SCENARIO cpus, DWORD dwFlags) override;
    IFACEMETHODIMP SetSerialization(const CREDENTIAL_PROVIDER_CREDENTIAL_SERIALIZATION* pcpcs) override;
    IFACEMETHODIMP Advise(ICredentialProviderEvents* pcpe, UINT_PTR upAdviseContext) override;
    IFACEMETHODIMP UnAdvise() override;
    IFACEMETHODIMP GetFieldDescriptorCount(DWORD* pdwCount) override;
    IFACEMETHODIMP GetFieldDescriptorAt(DWORD dwIndex, CREDENTIAL_PROVIDER_FIELD_DESCRIPTOR** ppcpfd) override;
    IFACEMETHODIMP GetCredentialCount(DWORD* pdwCount, DWORD* pdwDefault, BOOL* pbAutoLogonWithDefault) override;
    IFACEMETHODIMP GetCredentialAt(DWORD dwIndex, ICredentialProviderCredential** ppcpc) override;

    // ICredentialProviderSetUserArray: LogonUI calls it before GetCredentialCount on a V2 provider. The array is only kept; our single credential
    // is NOT tied to a user (GetUserSid S_FALSE), so LogonUI shows it as its own "Other user"-style tile.
    IFACEMETHODIMP SetUserArray(ICredentialProviderUserArray* users) override;

private:
    ~DmsProvider();

    LONG refs_ = 1;
    Scenario scenario_ = Scenario::Logon;
    bool universityOnly_ = false;
    DmsCredential* credential_ = nullptr;
    ICredentialProviderEvents* events_ = nullptr;
    ICredentialProviderUserArray* users_ = nullptr;
};

}  // namespace dms
