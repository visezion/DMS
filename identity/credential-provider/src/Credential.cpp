#include "Credential.h"

#include <ntsecapi.h>
#include <shlobj.h>

#include <cstring>

#include "Clsid.h"
#include "KerbPack.h"
#include "LocalAccount.h"
#include "Messages.h"
#include "PipeClient.h"
#include "Protocol.h"

#define DMS_GUARD_BEGIN try {
#define DMS_GUARD_END(failure) } catch (...) { return (failure); }

namespace dms {

namespace {

struct FieldDescriptorInfo {
    CREDENTIAL_PROVIDER_FIELD_TYPE type;
    const wchar_t* label;
    const GUID* guid;
};

const FieldDescriptorInfo kFields[FID_COUNT] = {
    {CPFT_TILE_IMAGE, L"Image", &CPFG_CREDENTIAL_PROVIDER_LOGO},
    {CPFT_LARGE_TEXT, L"Title", &CPFG_CREDENTIAL_PROVIDER_LABEL},
    {CPFT_EDIT_TEXT, L"User name", &CPFG_LOGON_USERNAME},
    {CPFT_PASSWORD_TEXT, L"Password", &CPFG_LOGON_PASSWORD},
    {CPFT_PASSWORD_TEXT, L"Current password", &GUID_NULL},
    {CPFT_PASSWORD_TEXT, L"New password", &GUID_NULL},
    {CPFT_PASSWORD_TEXT, L"Confirm new password", &GUID_NULL},
    {CPFT_SUBMIT_BUTTON, L"Submit", &GUID_NULL},
    {CPFT_SMALL_TEXT, L"Status", &GUID_NULL},
    {CPFT_SMALL_TEXT, L"Help", &GUID_NULL},
};

CREDENTIAL_PROVIDER_FIELD_STATE ToFieldState(Visibility v) {
    switch (v) {
        case Visibility::Hidden: return CPFS_HIDDEN;
        case Visibility::InBothTiles: return CPFS_DISPLAY_IN_BOTH;
        default: return CPFS_DISPLAY_IN_SELECTED_TILE;
    }
}

Operation ToOperation(Scenario s) {
    switch (s) {
        case Scenario::Unlock: return Operation::Unlock;
        case Scenario::ChangePassword: return Operation::ChangePassword;
        default: return Operation::Logon;
    }
}

const char* UsageName(Scenario s) {
    switch (s) {
        case Scenario::Unlock: return "CPUS_UNLOCK_WORKSTATION";
        case Scenario::ChangePassword: return "CPUS_CHANGE_PASSWORD";
        default: return "CPUS_LOGON";
    }
}

// A fresh request id as 36 ASCII characters (a GUID without braces).
bool NewRequestId(char (&out)[40]) {
    GUID guid;
    if (FAILED(CoCreateGuid(&guid))) return false;
    wchar_t wide[64];
    if (StringFromGUID2(guid, wide, 64) <= 2) return false;
    size_t n = 0;
    for (size_t i = 1; wide[i] && wide[i] != L'}' && n < 38; ++i) out[n++] = static_cast<char>(wide[i]);
    out[n] = '\0';
    return n > 0;
}

bool LookupNegotiatePackage(ULONG* package) {
    HANDLE lsa = nullptr;
    if (LsaConnectUntrusted(&lsa) != 0) return false;
    char name[] = "Negotiate";
    LSA_STRING lsaName;
    lsaName.Buffer = name;
    lsaName.Length = static_cast<USHORT>(sizeof(name) - 1);
    lsaName.MaximumLength = static_cast<USHORT>(sizeof(name));
    NTSTATUS status = LsaLookupAuthenticationPackage(lsa, &lsaName, package);
    LsaDeregisterLogonProcess(lsa);
    return status == 0;
}

// The identity returned by the service must be a plain NetBIOS-style domain and a user name; reject anything odd before packing it.
bool IsPlausibleIdentity(const std::wstring& domain, const std::wstring& user) {
    if (domain.empty() || user.empty() || domain.size() > 256 || user.size() > 256) return false;
    for (wchar_t c : domain) {
        if (c < 0x20 || c == L'\\' || c == L'@' || c == L'/') return false;
    }
    for (wchar_t c : user) {
        if (c < 0x20 || c == L'\\' || c == L'/') return false;
    }
    return true;
}

HBITMAP MakeLogoBitmap() {
    const int size = 128;
    BITMAPINFO info{};
    info.bmiHeader.biSize = sizeof(BITMAPINFOHEADER);
    info.bmiHeader.biWidth = size;
    info.bmiHeader.biHeight = -size;
    info.bmiHeader.biPlanes = 1;
    info.bmiHeader.biBitCount = 32;
    info.bmiHeader.biCompression = BI_RGB;
    void* bits = nullptr;
    HBITMAP bitmap = CreateDIBSection(nullptr, &info, DIB_RGB_COLORS, &bits, nullptr, 0);
    if (!bitmap || !bits) return bitmap;

    uint32_t* pixels = static_cast<uint32_t*>(bits);
    for (int i = 0; i < size * size; ++i) pixels[i] = 0xFF1F4E79;  // flat blue, opaque

    HDC dc = CreateCompatibleDC(nullptr);
    if (dc) {
        HGDIOBJ old = SelectObject(dc, bitmap);
        HFONT font = CreateFontW(44, 0, 0, 0, FW_BOLD, FALSE, FALSE, FALSE, DEFAULT_CHARSET, OUT_DEFAULT_PRECIS, CLIP_DEFAULT_PRECIS, CLEARTYPE_QUALITY,
                                 DEFAULT_PITCH | FF_SWISS, L"Segoe UI");
        HGDIOBJ oldFont = font ? SelectObject(dc, font) : nullptr;
        SetBkMode(dc, TRANSPARENT);
        SetTextColor(dc, RGB(255, 255, 255));
        RECT rect{0, 0, size, size};
        DrawTextW(dc, L"DMS", -1, &rect, DT_CENTER | DT_VCENTER | DT_SINGLELINE);
        GdiFlush();
        if (oldFont) SelectObject(dc, oldFont);
        if (font) DeleteObject(font);
        SelectObject(dc, old);
        DeleteDC(dc);
        for (int i = 0; i < size * size; ++i) pixels[i] |= 0xFF000000;  // GDI text leaves alpha 0
    }
    return bitmap;
}

}  // namespace

HRESULT AllocFieldDescriptor(DWORD index, CREDENTIAL_PROVIDER_FIELD_DESCRIPTOR** out) {
    if (!out) return E_POINTER;
    *out = nullptr;
    if (index >= FID_COUNT) return E_INVALIDARG;
    auto* descriptor = static_cast<CREDENTIAL_PROVIDER_FIELD_DESCRIPTOR*>(CoTaskMemAlloc(sizeof(CREDENTIAL_PROVIDER_FIELD_DESCRIPTOR)));
    if (!descriptor) return E_OUTOFMEMORY;
    std::memset(descriptor, 0, sizeof(*descriptor));
    descriptor->dwFieldID = index;
    descriptor->cpft = kFields[index].type;
    descriptor->guidFieldType = *kFields[index].guid;
    HRESULT hr = SHStrDupW(kFields[index].label, &descriptor->pszLabel);
    if (FAILED(hr)) {
        CoTaskMemFree(descriptor);
        return hr;
    }
    *out = descriptor;
    return S_OK;
}

DmsCredential::DmsCredential(Scenario scenario, const TileTexts& texts) : scenario_(scenario), texts_(texts) {}

DmsCredential::~DmsCredential() {
    WipeSecrets(false);
    if (events_) events_->Release();
}

ULONG DmsCredential::AddRef() { return static_cast<ULONG>(InterlockedIncrement(&refs_)); }

ULONG DmsCredential::Release() {
    LONG n = InterlockedDecrement(&refs_);
    if (n == 0) delete this;
    return static_cast<ULONG>(n);
}

HRESULT DmsCredential::QueryInterface(REFIID riid, void** ppv) {
    if (!ppv) return E_POINTER;
    *ppv = nullptr;
    if (IsEqualIID(riid, IID_IUnknown) || IsEqualIID(riid, __uuidof(ICredentialProviderCredential)) || IsEqualIID(riid, __uuidof(ICredentialProviderCredential2))) {
        *ppv = static_cast<ICredentialProviderCredential2*>(this);
        AddRef();
        return S_OK;
    }
    return E_NOINTERFACE;
}

HRESULT DmsCredential::Advise(ICredentialProviderCredentialEvents* pcpce) {
    DMS_GUARD_BEGIN
    if (events_) { events_->Release(); events_ = nullptr; }
    events_ = pcpce;
    if (events_) events_->AddRef();
    return S_OK;
    DMS_GUARD_END(E_FAIL)
}

HRESULT DmsCredential::UnAdvise() {
    DMS_GUARD_BEGIN
    if (events_) { events_->Release(); events_ = nullptr; }
    return S_OK;
    DMS_GUARD_END(E_FAIL)
}

void DmsCredential::WipeSecrets(bool clearUiFields) {
    password_.Wipe();
    oldPassword_.Wipe();
    newPassword_.Wipe();
    confirmPassword_.Wipe();
    inputTooLong_ = false;
    if (clearUiFields && events_) {
        events_->SetFieldString(this, FID_PASSWORD, L"");
        events_->SetFieldString(this, FID_OLD_PASSWORD, L"");
        events_->SetFieldString(this, FID_NEW_PASSWORD, L"");
        events_->SetFieldString(this, FID_CONFIRM_PASSWORD, L"");
    }
}

HRESULT DmsCredential::SetSelected(BOOL* pbAutoLogon) {
    DMS_GUARD_BEGIN
    if (!pbAutoLogon) return E_POINTER;
    *pbAutoLogon = FALSE;  // never auto-submit
    return S_OK;
    DMS_GUARD_END(E_FAIL)
}

HRESULT DmsCredential::SetDeselected() {
    DMS_GUARD_BEGIN
    WipeSecrets(true);
    return S_OK;
    DMS_GUARD_END(E_FAIL)
}

HRESULT DmsCredential::GetFieldState(DWORD id, CREDENTIAL_PROVIDER_FIELD_STATE* state, CREDENTIAL_PROVIDER_FIELD_INTERACTIVE_STATE* interactive) {
    DMS_GUARD_BEGIN
    if (!state || !interactive) return E_POINTER;
    if (id >= FID_COUNT) return E_INVALIDARG;
    *state = ToFieldState(VisibilityOf(scenario_, static_cast<FieldId>(id)));
    *interactive = (static_cast<FieldId>(id) == FocusField(scenario_, username_.empty())) ? CPFIS_FOCUSED : CPFIS_NONE;
    return S_OK;
    DMS_GUARD_END(E_FAIL)
}

HRESULT DmsCredential::GetStringValue(DWORD id, PWSTR* ppsz) {
    DMS_GUARD_BEGIN
    if (!ppsz) return E_POINTER;
    *ppsz = nullptr;
    switch (id) {
        case FID_TITLE: return SHStrDupW(texts_.label.c_str(), ppsz);
        case FID_HELP: return SHStrDupW(texts_.help.c_str(), ppsz);
        case FID_USERNAME: return SHStrDupW(username_.c_str(), ppsz);
        case FID_STATUS: return SHStrDupW(L"", ppsz);
        case FID_SUBMIT: return SHStrDupW(scenario_ == Scenario::ChangePassword ? L"Change password" : L"Sign in", ppsz);
        case FID_PASSWORD:
        case FID_OLD_PASSWORD:
        case FID_NEW_PASSWORD:
        case FID_CONFIRM_PASSWORD:
            return SHStrDupW(L"", ppsz);  // secrets are never handed back to the UI
        default: return E_INVALIDARG;
    }
    DMS_GUARD_END(E_FAIL)
}

HRESULT DmsCredential::GetBitmapValue(DWORD id, HBITMAP* phbmp) {
    DMS_GUARD_BEGIN
    if (!phbmp) return E_POINTER;
    *phbmp = nullptr;
    if (id != FID_LOGO) return E_INVALIDARG;
    *phbmp = MakeLogoBitmap();
    return *phbmp ? S_OK : E_FAIL;
    DMS_GUARD_END(E_FAIL)
}

HRESULT DmsCredential::GetCheckboxValue(DWORD, BOOL*, PWSTR*) { return E_NOTIMPL; }

HRESULT DmsCredential::GetSubmitButtonValue(DWORD id, DWORD* adjacent) {
    DMS_GUARD_BEGIN
    if (!adjacent) return E_POINTER;
    if (id != FID_SUBMIT) return E_INVALIDARG;
    *adjacent = SubmitAdjacentField(scenario_);
    return S_OK;
    DMS_GUARD_END(E_FAIL)
}

HRESULT DmsCredential::GetComboBoxValueCount(DWORD, DWORD*, DWORD*) { return E_NOTIMPL; }
HRESULT DmsCredential::GetComboBoxValueAt(DWORD, DWORD, PWSTR*) { return E_NOTIMPL; }
HRESULT DmsCredential::SetCheckboxValue(DWORD, BOOL) { return E_NOTIMPL; }
HRESULT DmsCredential::SetComboBoxSelectedValue(DWORD, DWORD) { return E_NOTIMPL; }
HRESULT DmsCredential::CommandLinkClicked(DWORD) { return E_NOTIMPL; }

HRESULT DmsCredential::SetStringValue(DWORD id, PCWSTR text) {
    DMS_GUARD_BEGIN
    if (text == nullptr) text = L"";
    bool fits = true;
    switch (id) {
        case FID_USERNAME: username_.assign(text, wcsnlen(text, kMaxNameChars + 1)); return S_OK;
        case FID_PASSWORD: fits = password_.Set(text); break;
        case FID_OLD_PASSWORD: fits = oldPassword_.Set(text); break;
        case FID_NEW_PASSWORD: fits = newPassword_.Set(text); break;
        case FID_CONFIRM_PASSWORD: fits = confirmPassword_.Set(text); break;
        default: return E_INVALIDARG;
    }
    if (!fits) inputTooLong_ = true;
    return S_OK;
    DMS_GUARD_END(E_FAIL)
}

HRESULT DmsCredential::GetUserSid(PWSTR* ppszSid) {
    // The tile is not tied to one Windows account: S_FALSE with no SID is the documented answer.
    if (ppszSid) *ppszSid = nullptr;
    return S_FALSE;
}

HRESULT DmsCredential::Fail(PWSTR* text, CREDENTIAL_PROVIDER_STATUS_ICON* icon, const std::wstring& message, CREDENTIAL_PROVIDER_STATUS_ICON kind) {
    if (text) {
        *text = nullptr;
        SHStrDupW(message.c_str(), text);
    }
    if (icon) *icon = kind;
    return S_OK;
}

HRESULT DmsCredential::GetSerialization(CREDENTIAL_PROVIDER_GET_SERIALIZATION_RESPONSE* pcpgsr, CREDENTIAL_PROVIDER_CREDENTIAL_SERIALIZATION* pcpcs,
                                        PWSTR* ppszOptionalStatusText, CREDENTIAL_PROVIDER_STATUS_ICON* pcpsiOptionalStatusIcon) {
    if (!pcpgsr || !pcpcs || !ppszOptionalStatusText || !pcpsiOptionalStatusIcon) return E_POINTER;
    *pcpgsr = CPGSR_NO_CREDENTIAL_NOT_FINISHED;
    *ppszOptionalStatusText = nullptr;
    *pcpsiOptionalStatusIcon = CPSI_NONE;
    try {
        return GetSerializationImpl(pcpgsr, pcpcs, ppszOptionalStatusText, pcpsiOptionalStatusIcon);
    } catch (...) {
        WipeSecrets(false);
        *pcpgsr = CPGSR_NO_CREDENTIAL_NOT_FINISHED;
        return Fail(ppszOptionalStatusText, pcpsiOptionalStatusIcon, L"Sign-in could not be completed. Please try again.", CPSI_ERROR);
    }
}

HRESULT DmsCredential::GetSerializationImpl(CREDENTIAL_PROVIDER_GET_SERIALIZATION_RESPONSE* pcpgsr, CREDENTIAL_PROVIDER_CREDENTIAL_SERIALIZATION* pcpcs,
                                            PWSTR* ppszOptionalStatusText, CREDENTIAL_PROVIDER_STATUS_ICON* pcpsiOptionalStatusIcon) {
    std::memset(pcpcs, 0, sizeof(*pcpcs));

    // 1. Validate what was typed. Nothing leaves the process if it is incomplete.
    if (inputTooLong_) return Fail(ppszOptionalStatusText, pcpsiOptionalStatusIcon, InputCheckMessage(InputCheck::TooLong), CPSI_ERROR);
    Inputs inputs;
    inputs.username = username_.c_str();
    inputs.password = password_.c_str();
    inputs.oldPassword = oldPassword_.c_str();
    inputs.newPassword = newPassword_.c_str();
    inputs.confirmPassword = confirmPassword_.c_str();
    InputCheck check = CheckInputs(scenario_, inputs);
    if (check != InputCheck::Ok) return Fail(ppszOptionalStatusText, pcpsiOptionalStatusIcon, InputCheckMessage(check), CPSI_WARNING);

    // 1b. Break-glass local account (".\name" or "<this computer>\name"): the DMS service is not involved, Windows authenticates the local account.
    wchar_t computerName[MAX_COMPUTERNAME_LENGTH + 1] = {};
    DWORD computerNameChars = MAX_COMPUTERNAME_LENGTH + 1;
    if (!GetComputerNameW(computerName, &computerNameChars)) computerName[0] = L'\0';
    std::wstring localUser;
    if (ClassifyLocalAccount(username_, computerName, localUser)) {
        if (scenario_ == Scenario::ChangePassword) {
            return Fail(ppszOptionalStatusText, pcpsiOptionalStatusIcon, L"Local accounts: change the password in Windows settings.", CPSI_WARNING);
        }
        return SerializeLocalLogon(computerName, localUser, pcpgsr, pcpcs, ppszOptionalStatusText, pcpsiOptionalStatusIcon);
    }

    // 2. Build the request straight into a wiped-on-exit buffer and talk to the local service.
    char requestId[40];
    if (!NewRequestId(requestId)) return Fail(ppszOptionalStatusText, pcpsiOptionalStatusIcon, TransportMessage(Transport::IoError), CPSI_ERROR);
    DWORD session = 0;
    ProcessIdToSessionId(GetCurrentProcessId(), &session);

    const bool change = scenario_ == Scenario::ChangePassword;
    PipeResult reply;
    {
        SecureBytes frame(4 + kMaxMessageBytes);
        RequestFields fields;
        fields.op = ToOperation(scenario_);
        fields.username = username_.c_str();
        fields.password = change ? oldPassword_.c_str() : password_.c_str();
        fields.newPassword = change ? newPassword_.c_str() : nullptr;
        fields.requestId = requestId;
        fields.sessionId = session;
        fields.usage = UsageName(scenario_);
        if (!BuildRequestFrame(fields, frame)) {
            return Fail(ppszOptionalStatusText, pcpsiOptionalStatusIcon, TransportMessage(Transport::TooLarge), CPSI_ERROR);
        }
        PipeOptions options;
        options.pipeName = DMS_PIPE_NAME;
        reply = CallService(options, frame);
        frame.Wipe();
    }

    if (reply.status != Transport::Ok) {
        return Fail(ppszOptionalStatusText, pcpsiOptionalStatusIcon, TransportMessage(reply.status), CPSI_ERROR);
    }
    ServiceResponse response;
    if (!ParseResponse(reply.body, response) || response.requestId != requestId) {
        return Fail(ppszOptionalStatusText, pcpsiOptionalStatusIcon, TransportMessage(Transport::BadResponse), CPSI_ERROR);
    }

    // 3. Anything but ok is shown as the service worded it; the standard Windows tile stays available.
    if (response.result != Result::Ok) {
        if (events_) events_->SetFieldString(this, FID_PASSWORD, L"");
        password_.Wipe();
        oldPassword_.Wipe();
        newPassword_.Wipe();
        confirmPassword_.Wipe();
        CREDENTIAL_PROVIDER_STATUS_ICON icon = (response.result == Result::Unavailable || response.result == Result::MustChange) ? CPSI_WARNING : CPSI_ERROR;
        return Fail(ppszOptionalStatusText, pcpsiOptionalStatusIcon, ResultMessage(response.result, response.message), icon);
    }

    // 4. ok. A password change is complete (OpenLDAP and the directory were updated by the bridge): nothing to hand to Windows.
    if (change) {
        WipeSecrets(true);
        *pcpgsr = CPGSR_NO_CREDENTIAL_FINISHED;
        return Fail(ppszOptionalStatusText, pcpsiOptionalStatusIcon, L"Your password was changed.", CPSI_SUCCESS);
    }

    // 5. ok for logon/unlock: pack for Negotiate and let Winlogon/LSA do the real, native logon.
    if (!IsPlausibleIdentity(response.domain, response.username)) {
        return Fail(ppszOptionalStatusText, pcpsiOptionalStatusIcon, TransportMessage(Transport::BadResponse), CPSI_ERROR);
    }
    return PackLogon(response.domain, response.username, pcpgsr, pcpcs, ppszOptionalStatusText, pcpsiOptionalStatusIcon, TransportMessage(Transport::BadResponse));
}

HRESULT DmsCredential::SerializeLocalLogon(const std::wstring& computerName, const std::wstring& localUser, CREDENTIAL_PROVIDER_GET_SERIALIZATION_RESPONSE* pcpgsr,
                                           CREDENTIAL_PROVIDER_CREDENTIAL_SERIALIZATION* pcpcs, PWSTR* ppszOptionalStatusText,
                                           CREDENTIAL_PROVIDER_STATUS_ICON* pcpsiOptionalStatusIcon) {
    if (!IsPlausibleIdentity(computerName, localUser)) {
        return Fail(ppszOptionalStatusText, pcpsiOptionalStatusIcon, L"This local account name cannot be used.", CPSI_ERROR);
    }
    return PackLogon(computerName, localUser, pcpgsr, pcpcs, ppszOptionalStatusText, pcpsiOptionalStatusIcon, L"This local account name cannot be used.");
}

// Packs domain\user and the typed password for Negotiate and hands it to Winlogon; wipes the typed secrets on success.
HRESULT DmsCredential::PackLogon(const std::wstring& domain, const std::wstring& user, CREDENTIAL_PROVIDER_GET_SERIALIZATION_RESPONSE* pcpgsr,
                                 CREDENTIAL_PROVIDER_CREDENTIAL_SERIALIZATION* pcpcs, PWSTR* ppszOptionalStatusText,
                                 CREDENTIAL_PROVIDER_STATUS_ICON* pcpsiOptionalStatusIcon, const std::wstring& packFailureMessage) {
    ULONG package = 0;
    if (!LookupNegotiatePackage(&package)) {
        return Fail(ppszOptionalStatusText, pcpsiOptionalStatusIcon, L"Windows sign-in is not available right now. Try again.", CPSI_ERROR);
    }
    size_t size = KerbPackedSize(domain.c_str(), user.c_str(), password_.c_str());
    if (size == 0) return Fail(ppszOptionalStatusText, pcpsiOptionalStatusIcon, InputCheckMessage(InputCheck::TooLong), CPSI_ERROR);
    uint8_t* buffer = static_cast<uint8_t*>(CoTaskMemAlloc(size));
    if (!buffer) return E_OUTOFMEMORY;
    if (!KerbPack(scenario_ == Scenario::Unlock ? LogonKind::Unlock : LogonKind::Logon, domain.c_str(), user.c_str(), password_.c_str(), buffer, size)) {
        SecureZeroMemory(buffer, size);
        CoTaskMemFree(buffer);
        return Fail(ppszOptionalStatusText, pcpsiOptionalStatusIcon, packFailureMessage, CPSI_ERROR);
    }

    pcpcs->clsidCredentialProvider = CLSID_DmsCredentialProvider;
    pcpcs->rgbSerialization = buffer;  // freed by LogonUI (CoTaskMemAlloc)
    pcpcs->cbSerialization = static_cast<ULONG>(size);
    pcpcs->ulAuthenticationPackage = package;

    // The typed password now lives only in the serialization.
    WipeSecrets(true);
    *pcpgsr = CPGSR_RETURN_CREDENTIAL_FINISHED;
    return S_OK;
}

HRESULT DmsCredential::ReportResult(NTSTATUS ntsStatus, NTSTATUS ntsSubstatus, PWSTR* ppszOptionalStatusText, CREDENTIAL_PROVIDER_STATUS_ICON* pcpsiOptionalStatusIcon) {
    DMS_GUARD_BEGIN
    if (!ppszOptionalStatusText || !pcpsiOptionalStatusIcon) return E_POINTER;
    *ppszOptionalStatusText = nullptr;
    *pcpsiOptionalStatusIcon = CPSI_NONE;
    WipeSecrets(true);
    if (ntsStatus == 0) return S_OK;
    return Fail(ppszOptionalStatusText, pcpsiOptionalStatusIcon, NtStatusMessage(static_cast<uint32_t>(ntsStatus), static_cast<uint32_t>(ntsSubstatus)), CPSI_ERROR);
    DMS_GUARD_END(E_FAIL)
}

}  // namespace dms
