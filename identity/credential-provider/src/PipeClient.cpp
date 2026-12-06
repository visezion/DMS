#include "PipeClient.h"

#include <vector>

#include "Protocol.h"

namespace dms {

namespace {

struct HandleCloser {
    HANDLE h;
    explicit HandleCloser(HANDLE handle) : h(handle) {}
    ~HandleCloser() { if (h && h != INVALID_HANDLE_VALUE) CloseHandle(h); }
};

DWORD Remaining(ULONGLONG deadline) {
    ULONGLONG now = GetTickCount64();
    return now >= deadline ? 0 : static_cast<DWORD>(deadline - now);
}

enum class IoResult { Done, Timeout, Failed, Eof };

// One overlapped read or write of exactly `size` bytes (loops on partial transfers) within the deadline.
IoResult TransferExactly(HANDLE pipe, uint8_t* buffer, size_t size, bool write, ULONGLONG deadline) {
    HANDLE event = CreateEventW(nullptr, TRUE, FALSE, nullptr);
    if (!event) return IoResult::Failed;
    HandleCloser closeEvent(event);

    size_t done = 0;
    while (done < size) {
        OVERLAPPED ov{};
        ov.hEvent = event;
        ResetEvent(event);
        DWORD chunk = static_cast<DWORD>(size - done);
        BOOL started = write ? WriteFile(pipe, buffer + done, chunk, nullptr, &ov) : ReadFile(pipe, buffer + done, chunk, nullptr, &ov);
        DWORD transferred = 0;
        if (!started) {
            DWORD error = GetLastError();
            if (error == ERROR_BROKEN_PIPE || error == ERROR_PIPE_NOT_CONNECTED) return write ? IoResult::Failed : IoResult::Eof;
            if (error != ERROR_IO_PENDING) return IoResult::Failed;
            DWORD wait = WaitForSingleObject(event, Remaining(deadline));
            if (wait != WAIT_OBJECT_0) {
                CancelIoEx(pipe, &ov);
                GetOverlappedResult(pipe, &ov, &transferred, TRUE);  // let the cancelled request finish before the OVERLAPPED goes away
                return IoResult::Timeout;
            }
            if (!GetOverlappedResult(pipe, &ov, &transferred, FALSE)) {
                DWORD e2 = GetLastError();
                return (e2 == ERROR_BROKEN_PIPE) ? (write ? IoResult::Failed : IoResult::Eof) : IoResult::Failed;
            }
        } else if (!GetOverlappedResult(pipe, &ov, &transferred, TRUE)) {
            return IoResult::Failed;
        }
        if (transferred == 0) return write ? IoResult::Failed : IoResult::Eof;
        done += transferred;
    }
    return IoResult::Done;
}

}  // namespace

bool IsPipeServerSystem(HANDLE pipe) {
    ULONG pid = 0;
    if (!GetNamedPipeServerProcessId(pipe, &pid) || pid == 0) return false;

    HANDLE process = OpenProcess(PROCESS_QUERY_LIMITED_INFORMATION, FALSE, pid);
    if (!process) return false;
    HandleCloser closeProcess(process);

    HANDLE token = nullptr;
    if (!OpenProcessToken(process, TOKEN_QUERY, &token)) return false;
    HandleCloser closeToken(token);

    DWORD needed = 0;
    GetTokenInformation(token, TokenUser, nullptr, 0, &needed);
    if (needed == 0 || needed > 4096) return false;
    std::vector<uint8_t> buffer(needed);
    if (!GetTokenInformation(token, TokenUser, buffer.data(), needed, &needed)) return false;
    const TOKEN_USER* user = reinterpret_cast<const TOKEN_USER*>(buffer.data());

    uint8_t systemSid[SECURITY_MAX_SID_SIZE];
    DWORD sidSize = sizeof(systemSid);
    if (!CreateWellKnownSid(WinLocalSystemSid, nullptr, systemSid, &sidSize)) return false;
    return EqualSid(user->User.Sid, systemSid) != FALSE;
}

PipeResult CallService(const PipeOptions& options, const SecureBytes& frame) {
    PipeResult result;
    try {
        if (!options.pipeName || !frame.ok() || frame.size() < 5) {
            result.status = Transport::IoError;
            return result;
        }
        ULONGLONG deadline = GetTickCount64() + options.timeoutMs;

        HANDLE pipe = INVALID_HANDLE_VALUE;
        for (;;) {
            // SECURITY_IDENTIFICATION: the server may learn who we are but cannot act as us.
            pipe = CreateFileW(options.pipeName, GENERIC_READ | GENERIC_WRITE, 0, nullptr, OPEN_EXISTING,
                               FILE_FLAG_OVERLAPPED | SECURITY_SQOS_PRESENT | SECURITY_IDENTIFICATION, nullptr);
            if (pipe != INVALID_HANDLE_VALUE) break;
            DWORD error = GetLastError();
            if (error == ERROR_FILE_NOT_FOUND || error == ERROR_PATH_NOT_FOUND) {
                result.status = Transport::NotRunning;
                return result;
            }
            if (error != ERROR_PIPE_BUSY) {
                result.status = (error == ERROR_ACCESS_DENIED) ? Transport::ServerNotSystem : Transport::IoError;
                return result;
            }
            DWORD wait = Remaining(deadline);
            if (wait == 0 || !WaitNamedPipeW(options.pipeName, wait)) {
                result.status = Transport::Timeout;
                return result;
            }
        }
        HandleCloser closePipe(pipe);

        if (options.requireSystemServer && !IsPipeServerSystem(pipe)) {
            result.status = Transport::ServerNotSystem;  // nothing has been written yet
            return result;
        }

        // The frame is written from the caller's buffer, which the caller wipes; no copy is made here.
        IoResult io = TransferExactly(pipe, const_cast<uint8_t*>(frame.data()), frame.size(), true, deadline);
        if (io != IoResult::Done) {
            result.status = (io == IoResult::Timeout) ? Transport::Timeout : Transport::IoError;
            return result;
        }

        uint8_t header[4];
        io = TransferExactly(pipe, header, 4, false, deadline);
        if (io != IoResult::Done) {
            result.status = (io == IoResult::Timeout) ? Transport::Timeout : Transport::IoError;
            return result;
        }
        uint32_t length = 0;
        if (!ParseFrameLength(header, length)) {
            result.status = Transport::BadResponse;
            return result;
        }
        std::string body(length, '\0');
        io = TransferExactly(pipe, reinterpret_cast<uint8_t*>(&body[0]), length, false, deadline);
        if (io != IoResult::Done) {
            result.status = (io == IoResult::Timeout) ? Transport::Timeout : Transport::IoError;
            return result;
        }
        result.status = Transport::Ok;
        result.body = std::move(body);
        return result;
    } catch (...) {
        result.status = Transport::IoError;
        result.body.clear();
        return result;
    }
}

}  // namespace dms
