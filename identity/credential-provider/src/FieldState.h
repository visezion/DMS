#pragma once
// The tile's field layout and per-scenario rules. Pure (no COM): the credential translates these values into
// CREDENTIAL_PROVIDER_FIELD_STATE / INTERACTIVE_STATE.
#include <cstddef>
#include <string>

namespace dms {

enum class Scenario { Logon, Unlock, ChangePassword };

// Field ids are indexes into the field descriptor table (stable numbers: LogonUI refers to them).
enum FieldId : unsigned {
    FID_LOGO = 0,
    FID_TITLE,
    FID_USERNAME,
    FID_PASSWORD,
    FID_OLD_PASSWORD,
    FID_NEW_PASSWORD,
    FID_CONFIRM_PASSWORD,
    FID_SUBMIT,
    FID_STATUS,
    FID_HELP,
    FID_COUNT
};

enum class FieldKind { TileImage, LargeText, SmallText, EditText, PasswordText, SubmitButton };

FieldKind KindOf(FieldId id);

enum class Visibility { Hidden, InSelectedTile, InBothTiles };

Visibility VisibilityOf(Scenario scenario, FieldId id);

// The field the submit button sits next to.
FieldId SubmitAdjacentField(Scenario scenario);

// The field that should take focus given what is already typed.
FieldId FocusField(Scenario scenario, bool usernameEmpty);

enum class InputCheck { Ok, MissingUsername, MissingPassword, MissingOldPassword, MissingNewPassword, ConfirmMismatch, NewSameAsOld, TooLong };

struct Inputs {
    const wchar_t* username = L"";
    const wchar_t* password = L"";
    const wchar_t* oldPassword = L"";
    const wchar_t* newPassword = L"";
    const wchar_t* confirmPassword = L"";
};

// Checks what the user typed before anything is sent to the service.
InputCheck CheckInputs(Scenario scenario, const Inputs& in);

std::wstring InputCheckMessage(InputCheck check);

}  // namespace dms
