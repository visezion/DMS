#pragma once
#include <windows.h>
#include <credentialprovider.h>

namespace dms {

// ICredentialProviderFilter: in university_only mode hides every other provider on the sign-in, unlock and change-password screens.
// The decision itself is ComputeFilterAllow (FilterRules.h). Every method catches all C++ exceptions.
class DmsProviderFilter final : public ICredentialProviderFilter {
public:
    DmsProviderFilter();

    IFACEMETHODIMP_(ULONG) AddRef() override;
    IFACEMETHODIMP_(ULONG) Release() override;
    IFACEMETHODIMP QueryInterface(REFIID riid, void** ppv) override;

    IFACEMETHODIMP Filter(CREDENTIAL_PROVIDER_USAGE_SCENARIO cpus, DWORD dwFlags, GUID* rgclsidProviders, BOOL* rgbAllow, DWORD cProviders) override;
    IFACEMETHODIMP UpdateRemoteCredential(const CREDENTIAL_PROVIDER_CREDENTIAL_SERIALIZATION* pcpcsIn, CREDENTIAL_PROVIDER_CREDENTIAL_SERIALIZATION* pcpcsOut) override;

private:
    ~DmsProviderFilter();

    LONG refs_ = 1;
};

}  // namespace dms
