#include <windows.h>

#include <atomic>
#include <string>
#include <thread>

#include "PipeClient.h"
#include "Protocol.h"
#include "TestFramework.h"

using namespace dms;

namespace {

std::wstring UniquePipeName() {
    return L"\\\\.\\pipe\\DmsCpTest-" + std::to_wstring(GetCurrentProcessId()) + L"-" + std::to_wstring(GetTickCount64());
}

void MakeFrame(SecureBytes& frame, const wchar_t* password) {
    RequestFields f;
    f.op = Operation::Logon;
    f.username = L"jdoe";
    f.password = password;
    f.requestId = "rid-1";
    f.usage = "CPUS_LOGON";
    BuildRequestFrame(f, frame);
}

bool CurrentProcessIsSystem() {
    PipeOptions unused;
    (void)unused;
    HANDLE token = nullptr;
    if (!OpenProcessToken(GetCurrentProcess(), TOKEN_QUERY, &token)) return false;
    uint8_t buffer[512];
    DWORD size = 0;
    bool system = false;
    if (GetTokenInformation(token, TokenUser, buffer, sizeof(buffer), &size)) {
        uint8_t sid[SECURITY_MAX_SID_SIZE];
        DWORD sidSize = sizeof(sid);
        if (CreateWellKnownSid(WinLocalSystemSid, nullptr, sid, &sidSize)) {
            system = EqualSid(reinterpret_cast<TOKEN_USER*>(buffer)->User.Sid, sid) != FALSE;
        }
    }
    CloseHandle(token);
    return system;
}

// A one-shot fake DmsLogonService: reads one framed request, remembers it, answers with `reply` (or stays silent when empty).
class FakeServer {
public:
    FakeServer(const std::wstring& name, std::string reply, bool answer = true) : reply_(std::move(reply)), answer_(answer) {
        pipe_ = CreateNamedPipeW(name.c_str(), PIPE_ACCESS_DUPLEX, PIPE_TYPE_BYTE | PIPE_READMODE_BYTE | PIPE_WAIT | PIPE_REJECT_REMOTE_CLIENTS, 1, 16384, 16384, 0, nullptr);
        thread_ = std::thread([this] { Run(); });
    }
    ~FakeServer() {
        if (thread_.joinable()) thread_.join();
        if (pipe_ != INVALID_HANDLE_VALUE) CloseHandle(pipe_);
    }
    bool valid() const { return pipe_ != INVALID_HANDLE_VALUE; }
    std::string request;

private:
    void Run() {
        if (pipe_ == INVALID_HANDLE_VALUE) return;
        if (!ConnectNamedPipe(pipe_, nullptr) && GetLastError() != ERROR_PIPE_CONNECTED) return;
        uint8_t header[4];
        DWORD read = 0;
        if (!ReadFile(pipe_, header, 4, &read, nullptr) || read != 4) return;
        uint32_t length = 0;
        if (!ParseFrameLength(header, length)) return;
        request.resize(length);
        DWORD got = 0;
        size_t total = 0;
        while (total < length && ReadFile(pipe_, &request[total], static_cast<DWORD>(length - total), &got, nullptr) && got > 0) total += got;
        if (answer_) {
            uint8_t out[4];
            WriteFrameLength(static_cast<uint32_t>(reply_.size()), out);
            DWORD written = 0;
            WriteFile(pipe_, out, 4, &written, nullptr);
            WriteFile(pipe_, reply_.data(), static_cast<DWORD>(reply_.size()), &written, nullptr);
            FlushFileBuffers(pipe_);
        } else {
            Sleep(1500);  // hold the connection open without answering
        }
        DisconnectNamedPipe(pipe_);
    }

    std::string reply_;
    bool answer_;
    HANDLE pipe_ = INVALID_HANDLE_VALUE;
    std::thread thread_;
};

}  // namespace

TEST(Pipe_client_round_trip_with_fake_service) {
    std::wstring name = UniquePipeName();
    std::string reply = "{\"v\":1,\"request_id\":\"rid-1\",\"result\":\"ok\",\"logon\":{\"domain\":\"D\",\"username\":\"jdoe\"}}";
    FakeServer server(name, reply);
    CHECK(server.valid());
    Sleep(50);

    SecureBytes frame(4 + kMaxMessageBytes);
    MakeFrame(frame, L"S3cret!");
    PipeOptions options;
    options.pipeName = name.c_str();
    options.requireSystemServer = false;
    options.timeoutMs = 3000;
    PipeResult result = CallService(options, frame);
    CHECK(result.status == Transport::Ok);
    CHECK_EQ(result.body, reply);

    ServiceResponse parsed;
    CHECK(ParseResponse(result.body, parsed));
    CHECK(parsed.result == Result::Ok);
}

TEST(Pipe_client_sends_nothing_to_a_server_that_is_not_SYSTEM) {
    if (CurrentProcessIsSystem()) return;  // the fake server would legitimately pass the check
    std::wstring name = UniquePipeName();
    FakeServer server(name, "{\"v\":1,\"result\":\"ok\"}");
    CHECK(server.valid());
    Sleep(50);

    SecureBytes frame(4 + kMaxMessageBytes);
    MakeFrame(frame, L"S3cret!");
    PipeOptions options;
    options.pipeName = name.c_str();
    options.requireSystemServer = true;  // production setting
    options.timeoutMs = 2000;
    PipeResult result = CallService(options, frame);
    CHECK(result.status == Transport::ServerNotSystem);
    CHECK(result.body.empty());

    // Unblock the fake server thread so it can exit: connect and send a harmless short frame.
    HANDLE unblock = CreateFileW(name.c_str(), GENERIC_READ | GENERIC_WRITE, 0, nullptr, OPEN_EXISTING, 0, nullptr);
    if (unblock != INVALID_HANDLE_VALUE) CloseHandle(unblock);
    // The server never received the password: it was not even read (the client closed before writing).
    CHECK(server.request.find("S3cret!") == std::string::npos);
}

TEST(Pipe_client_reports_service_not_running) {
    std::wstring name = UniquePipeName();
    SecureBytes frame(4 + kMaxMessageBytes);
    MakeFrame(frame, L"pw");
    PipeOptions options;
    options.pipeName = name.c_str();
    options.timeoutMs = 1000;
    CHECK(CallService(options, frame).status == Transport::NotRunning);
}

TEST(Pipe_client_times_out_when_the_service_stays_silent) {
    std::wstring name = UniquePipeName();
    FakeServer server(name, "", false);
    CHECK(server.valid());
    Sleep(50);

    SecureBytes frame(4 + kMaxMessageBytes);
    MakeFrame(frame, L"pw");
    PipeOptions options;
    options.pipeName = name.c_str();
    options.requireSystemServer = false;
    options.timeoutMs = 400;
    ULONGLONG start = GetTickCount64();
    PipeResult result = CallService(options, frame);
    ULONGLONG elapsed = GetTickCount64() - start;
    CHECK(result.status == Transport::Timeout);
    CHECK(elapsed >= 300 && elapsed < 1500);
}

TEST(Pipe_client_rejects_an_oversized_response_header) {
    std::wstring name = UniquePipeName();
    // The fake server announces 1 MiB: the client must refuse it without trying to read it.
    HANDLE pipe = CreateNamedPipeW(name.c_str(), PIPE_ACCESS_DUPLEX, PIPE_TYPE_BYTE | PIPE_WAIT | PIPE_REJECT_REMOTE_CLIENTS, 1, 16384, 16384, 0, nullptr);
    CHECK(pipe != INVALID_HANDLE_VALUE);
    if (pipe == INVALID_HANDLE_VALUE) return;
    std::thread server([&] {
        if (ConnectNamedPipe(pipe, nullptr) || GetLastError() == ERROR_PIPE_CONNECTED) {
            uint8_t req[4096];
            DWORD n = 0;
            ReadFile(pipe, req, sizeof(req), &n, nullptr);
            uint8_t header[4];
            WriteFrameLength(1024 * 1024, header);
            DWORD w = 0;
            WriteFile(pipe, header, 4, &w, nullptr);
            FlushFileBuffers(pipe);
            Sleep(200);
            DisconnectNamedPipe(pipe);
        }
    });
    Sleep(50);
    SecureBytes frame(4 + kMaxMessageBytes);
    MakeFrame(frame, L"pw");
    PipeOptions options;
    options.pipeName = name.c_str();
    options.requireSystemServer = false;
    options.timeoutMs = 2000;
    CHECK(CallService(options, frame).status == Transport::BadResponse);
    server.join();
    CloseHandle(pipe);
}
