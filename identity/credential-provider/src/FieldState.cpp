#include "FieldState.h"

#include "Protocol.h"

namespace dms {

namespace {

size_t Len(const wchar_t* s) {
    size_t n = 0;
    while (s && s[n]) ++n;
    return n;
}

bool Same(const wchar_t* a, const wchar_t* b) {
    size_t i = 0;
    for (; a[i] && b[i]; ++i) {
        if (a[i] != b[i]) return false;
    }
    return a[i] == b[i];
}

}  // namespace

FieldKind KindOf(FieldId id) {
    switch (id) {
        case FID_LOGO: return FieldKind::TileImage;
        case FID_TITLE: return FieldKind::LargeText;
        case FID_USERNAME: return FieldKind::EditText;
        case FID_PASSWORD:
        case FID_OLD_PASSWORD:
        case FID_NEW_PASSWORD:
        case FID_CONFIRM_PASSWORD: return FieldKind::PasswordText;
        case FID_SUBMIT: return FieldKind::SubmitButton;
        default: return FieldKind::SmallText;
    }
}

Visibility VisibilityOf(Scenario scenario, FieldId id) {
    bool change = scenario == Scenario::ChangePassword;
    switch (id) {
        case FID_LOGO:
        case FID_TITLE: return Visibility::InBothTiles;
        case FID_USERNAME:
        case FID_SUBMIT:
        case FID_STATUS: return Visibility::InSelectedTile;
        case FID_PASSWORD: return change ? Visibility::Hidden : Visibility::InSelectedTile;
        case FID_OLD_PASSWORD:
        case FID_NEW_PASSWORD:
        case FID_CONFIRM_PASSWORD: return change ? Visibility::InSelectedTile : Visibility::Hidden;
        case FID_HELP: return change ? Visibility::Hidden : Visibility::InSelectedTile;
        default: return Visibility::Hidden;
    }
}

FieldId SubmitAdjacentField(Scenario scenario) {
    return scenario == Scenario::ChangePassword ? FID_CONFIRM_PASSWORD : FID_PASSWORD;
}

FieldId FocusField(Scenario scenario, bool usernameEmpty) {
    if (usernameEmpty) return FID_USERNAME;
    return scenario == Scenario::ChangePassword ? FID_OLD_PASSWORD : FID_PASSWORD;
}

InputCheck CheckInputs(Scenario scenario, const Inputs& in) {
    if (Len(in.username) == 0) return InputCheck::MissingUsername;
    if (Len(in.username) > kMaxNameChars) return InputCheck::TooLong;
    if (scenario != Scenario::ChangePassword) {
        if (Len(in.password) == 0) return InputCheck::MissingPassword;
        if (Len(in.password) > kMaxFieldChars) return InputCheck::TooLong;
        return InputCheck::Ok;
    }
    if (Len(in.oldPassword) == 0) return InputCheck::MissingOldPassword;
    if (Len(in.newPassword) == 0) return InputCheck::MissingNewPassword;
    if (Len(in.oldPassword) > kMaxFieldChars || Len(in.newPassword) > kMaxFieldChars || Len(in.confirmPassword) > kMaxFieldChars) return InputCheck::TooLong;
    if (!Same(in.newPassword, in.confirmPassword)) return InputCheck::ConfirmMismatch;
    if (Same(in.newPassword, in.oldPassword)) return InputCheck::NewSameAsOld;
    return InputCheck::Ok;
}

std::wstring InputCheckMessage(InputCheck check) {
    switch (check) {
        case InputCheck::Ok: return L"";
        case InputCheck::MissingUsername: return L"Enter your user name.";
        case InputCheck::MissingPassword: return L"Enter your password.";
        case InputCheck::MissingOldPassword: return L"Enter your current password.";
        case InputCheck::MissingNewPassword: return L"Enter a new password.";
        case InputCheck::ConfirmMismatch: return L"The new password and its confirmation do not match.";
        case InputCheck::NewSameAsOld: return L"The new password must be different from the current one.";
        case InputCheck::TooLong: return L"The entered text is too long.";
    }
    return L"";
}

}  // namespace dms
