#include "TileConfig.h"

#include <windows.h>
#include <shlobj.h>

#include "Json.h"
#include "Messages.h"
#include "Protocol.h"

namespace dms {

TileTexts ParseTileTexts(const std::string& jsonUtf8) {
    TileTexts texts;
    JsonValue root;
    if (!ParseJson(jsonUtf8, root) || root.type != JsonValue::Type::Object) return texts;

    std::wstring label = SanitizeForDisplay(root.GetString("tile_label"), 80);
    std::wstring help = SanitizeForDisplay(root.GetString("tile_help"), 300);
    if (!label.empty()) texts.label = label;
    if (!help.empty()) texts.help = help;
    const JsonValue* only = root.Find("university_only");
    texts.universityOnly = only != nullptr && only->type == JsonValue::Type::Bool && only->boolean;
    return texts;
}

TileTexts LoadTileTexts() {
    try {
        PWSTR folder = nullptr;
        if (FAILED(SHGetKnownFolderPath(FOLDERID_ProgramData, 0, nullptr, &folder)) || folder == nullptr) return TileTexts();
        std::wstring path = folder;
        CoTaskMemFree(folder);
        path += L"\\DMS\\Identity\\config.json";

        HANDLE file = CreateFileW(path.c_str(), GENERIC_READ, FILE_SHARE_READ | FILE_SHARE_WRITE, nullptr, OPEN_EXISTING, FILE_ATTRIBUTE_NORMAL, nullptr);
        if (file == INVALID_HANDLE_VALUE) return TileTexts();

        std::string content;
        LARGE_INTEGER size{};
        if (GetFileSizeEx(file, &size) && size.QuadPart > 0 && size.QuadPart <= static_cast<LONGLONG>(kJsonMaxBytes)) {
            content.resize(static_cast<size_t>(size.QuadPart));
            DWORD read = 0;
            if (!ReadFile(file, &content[0], static_cast<DWORD>(content.size()), &read, nullptr)) read = 0;
            content.resize(read);
        }
        CloseHandle(file);
        return ParseTileTexts(content);
    } catch (...) {
        return TileTexts();
    }
}

}  // namespace dms
