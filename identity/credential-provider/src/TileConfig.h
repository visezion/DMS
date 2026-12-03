#pragma once
// Tile texts from %ProgramData%\DMS\Identity\config.json (keys tile_label, tile_help), with safe defaults. Only these two keys are read.
#include <string>

namespace dms {

struct TileTexts {
    std::wstring label = L"University sign-in";
    std::wstring help = L"Sign in with your university user name and password.";
};

// Pure: parses a config document. Missing, wrong-typed, empty or over-long values keep the defaults.
TileTexts ParseTileTexts(const std::string& jsonUtf8);

// Reads the file (<= 64 KiB) from the DMS folder. Any failure returns the defaults.
TileTexts LoadTileTexts();

}  // namespace dms
