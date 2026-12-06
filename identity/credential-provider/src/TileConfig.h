#pragma once
// Tile texts and the university_only switch from %ProgramData%\DMS\Identity\config.json (keys tile_label, tile_help, university_only), with safe
// defaults. Only these three keys are read.
#include <string>

namespace dms {

struct TileTexts {
    std::wstring label = L"University sign-in";
    std::wstring help = L"Sign in with your university user name and password.";
    // true only for a literal JSON true; anything else (missing, "true", 1, null...) is false.
    bool universityOnly = false;
};

// Pure: parses a config document. Missing, wrong-typed, empty or over-long values keep the defaults.
TileTexts ParseTileTexts(const std::string& jsonUtf8);

// Reads the file (<= 64 KiB) from the DMS folder. Any failure returns the defaults.
TileTexts LoadTileTexts();

}  // namespace dms
