#pragma once
#include <windows.h>
#include <credentialprovider.h>
#include <shlwapi.h>

#include <string>

#include "FieldState.h"
#include "Secure.h"
#include "TileConfig.h"

namespace dms {

constexpr size_t kPasswordChars = 1024;

// Allocates (CoTaskMemAlloc) the descriptor of one field for ICredentialProvider::GetFieldDescriptorAt.
HRESULT AllocFieldDescriptor(DWORD index, CREDENTIAL_PROVIDER_FIELD_DESCRIPTOR** out);

// The single "University sign-in" tile. Implements ICredentialProviderCredential2 (and with it ICredentialProviderCredential).
// Every method catches all C++ exceptions: nothing may escape into LogonUI.
class DmsCredential final : public ICredentialProviderCredential2 {
public:
    DmsCredential(Scenario scenario, const TileTexts& texts);

    // IUnknown
    IFACEMETHODIMP_(ULONG) AddRef() override;
    IFACEMETHODIMP_(ULONG) Release() override;
    IFACEMETHODIMP QueryInterface(REFIID riid, void** ppv) override;

    // ICredentialProviderCredential
    IFACEMETHODIMP Advise(ICredentialProviderCredentialEvents* pcpce) override;
    IFACEMETHODIMP UnAdvise() override;
    IFACEMETHODIMP SetSelected(BOOL* pbAutoLogon) override;
    IFACEMETHODIMP SetDeselected() override;
    IFACEMETHODIMP GetFieldState(DWORD dwFieldID, CREDENTIAL_PROVIDER_FIELD_STATE* pcpfs, CREDENTIAL_PROVIDER_FIELD_INTERACTIVE_STATE* pcpfis) override;
    IFACEMETHODIMP GetStringValue(DWORD dwFieldID, PWSTR* ppsz) override;
    IFACEMETHODIMP GetBitmapValue(DWORD dwFieldID, HBITMAP* phbmp) override;
    IFACEMETHODIMP GetCheckboxValue(DWORD dwFieldID, BOOL* pbChecked, PWSTR* ppszLabel) override;
    IFACEMETHODIMP GetSubmitButtonValue(DWORD dwFieldID, DWORD* pdwAdjacentTo) override;
    IFACEMETHODIMP GetComboBoxValueCount(DWORD dwFieldID, DWORD* pcItems, DWORD* pdwSelectedItem) override;
    IFACEMETHODIMP GetComboBoxValueAt(DWORD dwFieldID, DWORD dwItem, PWSTR* ppszItem) override;
    IFACEMETHODIMP SetStringValue(DWORD dwFieldID, PCWSTR pwz) override;
    IFACEMETHODIMP SetCheckboxValue(DWORD dwFieldID, BOOL bChecked) override;
    IFACEMETHODIMP SetComboBoxSelectedValue(DWORD dwFieldID, DWORD dwSelectedItem) override;
    IFACEMETHODIMP CommandLinkClicked(DWORD dwFieldID) override;
    IFACEMETHODIMP GetSerialization(CREDENTIAL_PROVIDER_GET_SERIALIZATION_RESPONSE* pcpgsr, CREDENTIAL_PROVIDER_CREDENTIAL_SERIALIZATION* pcpcs,
                                    PWSTR* ppszOptionalStatusText, CREDENTIAL_PROVIDER_STATUS_ICON* pcpsiOptionalStatusIcon) override;
    IFACEMETHODIMP ReportResult(NTSTATUS ntsStatus, NTSTATUS ntsSubstatus, PWSTR* ppszOptionalStatusText, CREDENTIAL_PROVIDER_STATUS_ICON* pcpsiOptionalStatusIcon) override;

    // ICredentialProviderCredential2
    IFACEMETHODIMP GetUserSid(PWSTR* ppszSid) override;

private:
    ~DmsCredential();
    void WipeSecrets(bool clearUiFields);
    HRESULT GetSerializationImpl(CREDENTIAL_PROVIDER_GET_SERIALIZATION_RESPONSE* pcpgsr, CREDENTIAL_PROVIDER_CREDENTIAL_SERIALIZATION* pcpcs,
                                 PWSTR* ppszOptionalStatusText, CREDENTIAL_PROVIDER_STATUS_ICON* pcpsiOptionalStatusIcon);
    HRESULT SerializeLocalLogon(const std::wstring& computerName, const std::wstring& localUser, CREDENTIAL_PROVIDER_GET_SERIALIZATION_RESPONSE* pcpgsr,
                                CREDENTIAL_PROVIDER_CREDENTIAL_SERIALIZATION* pcpcs, PWSTR* ppszOptionalStatusText,
                                CREDENTIAL_PROVIDER_STATUS_ICON* pcpsiOptionalStatusIcon);
    HRESULT PackLogon(const std::wstring& domain, const std::wstring& user, CREDENTIAL_PROVIDER_GET_SERIALIZATION_RESPONSE* pcpgsr,
                      CREDENTIAL_PROVIDER_CREDENTIAL_SERIALIZATION* pcpcs, PWSTR* ppszOptionalStatusText, CREDENTIAL_PROVIDER_STATUS_ICON* pcpsiOptionalStatusIcon,
                      const std::wstring& packFailureMessage);
    static HRESULT Fail(PWSTR* text, CREDENTIAL_PROVIDER_STATUS_ICON* icon, const std::wstring& message, CREDENTIAL_PROVIDER_STATUS_ICON kind);

    LONG refs_ = 1;
    Scenario scenario_;
    TileTexts texts_;
    ICredentialProviderCredentialEvents* events_ = nullptr;
    std::wstring username_;
    SecretW<kPasswordChars> password_;
    SecretW<kPasswordChars> oldPassword_;
    SecretW<kPasswordChars> newPassword_;
    SecretW<kPasswordChars> confirmPassword_;
    bool inputTooLong_ = false;

};

}  // namespace dms
