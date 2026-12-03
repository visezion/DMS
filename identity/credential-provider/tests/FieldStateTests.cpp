#include <string>

#include "FieldState.h"
#include "TestFramework.h"

using namespace dms;

TEST(Fields_visibility_per_scenario) {
    for (Scenario s : {Scenario::Logon, Scenario::Unlock}) {
        CHECK(VisibilityOf(s, FID_USERNAME) == Visibility::InSelectedTile);
        CHECK(VisibilityOf(s, FID_PASSWORD) == Visibility::InSelectedTile);
        CHECK(VisibilityOf(s, FID_OLD_PASSWORD) == Visibility::Hidden);
        CHECK(VisibilityOf(s, FID_NEW_PASSWORD) == Visibility::Hidden);
        CHECK(VisibilityOf(s, FID_CONFIRM_PASSWORD) == Visibility::Hidden);
        CHECK(VisibilityOf(s, FID_SUBMIT) == Visibility::InSelectedTile);
        CHECK(VisibilityOf(s, FID_LOGO) == Visibility::InBothTiles);
        CHECK(VisibilityOf(s, FID_TITLE) == Visibility::InBothTiles);
        CHECK(SubmitAdjacentField(s) == FID_PASSWORD);
    }
    Scenario c = Scenario::ChangePassword;
    CHECK(VisibilityOf(c, FID_PASSWORD) == Visibility::Hidden);
    CHECK(VisibilityOf(c, FID_OLD_PASSWORD) == Visibility::InSelectedTile);
    CHECK(VisibilityOf(c, FID_NEW_PASSWORD) == Visibility::InSelectedTile);
    CHECK(VisibilityOf(c, FID_CONFIRM_PASSWORD) == Visibility::InSelectedTile);
    CHECK(SubmitAdjacentField(c) == FID_CONFIRM_PASSWORD);
}

TEST(Fields_kinds_and_ids_are_stable) {
    CHECK(KindOf(FID_LOGO) == FieldKind::TileImage);
    CHECK(KindOf(FID_TITLE) == FieldKind::LargeText);
    CHECK(KindOf(FID_USERNAME) == FieldKind::EditText);
    CHECK(KindOf(FID_PASSWORD) == FieldKind::PasswordText);
    CHECK(KindOf(FID_SUBMIT) == FieldKind::SubmitButton);
    CHECK(KindOf(FID_STATUS) == FieldKind::SmallText);
    CHECK_EQ(static_cast<int>(FID_COUNT), 10);
    CHECK_EQ(static_cast<int>(FID_USERNAME), 2);
}

TEST(Focus_goes_to_the_first_empty_input) {
    CHECK(FocusField(Scenario::Logon, true) == FID_USERNAME);
    CHECK(FocusField(Scenario::Logon, false) == FID_PASSWORD);
    CHECK(FocusField(Scenario::ChangePassword, false) == FID_OLD_PASSWORD);
}

TEST(Logon_input_checks) {
    Inputs in;
    CHECK(CheckInputs(Scenario::Logon, in) == InputCheck::MissingUsername);
    in.username = L"jdoe";
    CHECK(CheckInputs(Scenario::Logon, in) == InputCheck::MissingPassword);
    in.password = L"x";
    CHECK(CheckInputs(Scenario::Logon, in) == InputCheck::Ok);
    CHECK(CheckInputs(Scenario::Unlock, in) == InputCheck::Ok);

    std::wstring longName(300, L'a');
    in.username = longName.c_str();
    CHECK(CheckInputs(Scenario::Logon, in) == InputCheck::TooLong);
}

TEST(Change_password_input_checks) {
    Inputs in;
    in.username = L"jdoe";
    CHECK(CheckInputs(Scenario::ChangePassword, in) == InputCheck::MissingOldPassword);
    in.oldPassword = L"old";
    CHECK(CheckInputs(Scenario::ChangePassword, in) == InputCheck::MissingNewPassword);
    in.newPassword = L"new";
    in.confirmPassword = L"nex";
    CHECK(CheckInputs(Scenario::ChangePassword, in) == InputCheck::ConfirmMismatch);
    in.confirmPassword = L"new";
    CHECK(CheckInputs(Scenario::ChangePassword, in) == InputCheck::Ok);
    in.newPassword = L"old";
    in.confirmPassword = L"old";
    CHECK(CheckInputs(Scenario::ChangePassword, in) == InputCheck::NewSameAsOld);
}

TEST(Every_failed_check_has_a_message) {
    for (InputCheck c : {InputCheck::MissingUsername, InputCheck::MissingPassword, InputCheck::MissingOldPassword, InputCheck::MissingNewPassword,
                         InputCheck::ConfirmMismatch, InputCheck::NewSameAsOld, InputCheck::TooLong}) {
        CHECK(!InputCheckMessage(c).empty());
    }
    CHECK(InputCheckMessage(InputCheck::Ok).empty());
}
