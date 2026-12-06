#pragma once
// The only I/O the provider does besides the UI: one request/response exchange over the local named pipe of DmsLogonService.
// No network code. The password is sent only after the pipe server has been verified to run as LocalSystem.
#include <windows.h>

#include <string>

#include "Messages.h"
#include "Secure.h"

namespace dms {

constexpr DWORD kTotalTimeoutMs = 8000;  // contract: the tile waits at most 8 s

struct PipeOptions {
    const wchar_t* pipeName = nullptr;  // e.g. \\.\pipe\DmsLogon.v1
    DWORD timeoutMs = kTotalTimeoutMs;
    // Tests only: the production code leaves this true. When false any server identity is accepted.
    bool requireSystemServer = true;
};

struct PipeResult {
    Transport status = Transport::IoError;
    std::string body;  // response JSON on success
};

// Sends `frame` (already length-prefixed, see BuildRequestFrame) and reads one framed response. Never throws.
PipeResult CallService(const PipeOptions& options, const SecureBytes& frame);

// True when the process owning the pipe server end runs as LocalSystem. Fails closed (false) when this cannot be established.
bool IsPipeServerSystem(HANDLE pipe);

}  // namespace dms
