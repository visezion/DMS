#pragma once
// Fixed-capacity buffers for secrets. They never reallocate (so no stray copies are left behind) and are wiped on Wipe() and on destruction.
#include <windows.h>
#include <cstddef>
#include <cstdint>

namespace dms {

// A wide-character secret (a typed password). Capacity is fixed at compile time.
template <size_t Capacity>
class SecretW {
public:
    SecretW() { Wipe(); }
    ~SecretW() { Wipe(); }
    SecretW(const SecretW&) = delete;
    SecretW& operator=(const SecretW&) = delete;

    // Replaces the content. Returns false (and leaves the buffer empty) when the text does not fit.
    bool Set(const wchar_t* text) {
        Wipe();
        if (text == nullptr) return true;
        size_t n = 0;
        while (text[n] != L'\0') {
            if (n >= Capacity) { Wipe(); return false; }
            ++n;
        }
        for (size_t i = 0; i < n; ++i) data_[i] = text[i];
        length_ = n;
        data_[n] = L'\0';
        return true;
    }

    void Wipe() {
        SecureZeroMemory(data_, sizeof(data_));
        length_ = 0;
    }

    const wchar_t* c_str() const { return data_; }
    size_t size() const { return length_; }
    bool empty() const { return length_ == 0; }

private:
    wchar_t data_[Capacity + 1];
    size_t length_ = 0;
};

// A byte buffer of fixed capacity for an outgoing request (it contains the password in UTF-8).
class SecureBytes {
public:
    explicit SecureBytes(size_t capacity) : capacity_(capacity), data_(static_cast<uint8_t*>(::HeapAlloc(::GetProcessHeap(), HEAP_ZERO_MEMORY, capacity))) {}
    ~SecureBytes() { Wipe(); if (data_) ::HeapFree(::GetProcessHeap(), 0, data_); }
    SecureBytes(const SecureBytes&) = delete;
    SecureBytes& operator=(const SecureBytes&) = delete;

    bool ok() const { return data_ != nullptr; }
    bool Append(const void* bytes, size_t n) {
        if (!data_ || n > capacity_ - size_) { overflow_ = true; return false; }
        const uint8_t* src = static_cast<const uint8_t*>(bytes);
        for (size_t i = 0; i < n; ++i) data_[size_ + i] = src[i];
        size_ += n;
        return true;
    }
    bool AppendChar(char c) { return Append(&c, 1); }
    void Wipe() { if (data_) SecureZeroMemory(data_, capacity_); size_ = 0; }
    bool overflowed() const { return overflow_; }

    const uint8_t* data() const { return data_; }
    uint8_t* mutable_data() { return data_; }
    size_t size() const { return size_; }
    size_t capacity() const { return capacity_; }
    void SetSize(size_t n) { size_ = n <= capacity_ ? n : capacity_; }

private:
    size_t capacity_;
    uint8_t* data_;
    size_t size_ = 0;
    bool overflow_ = false;
};

}  // namespace dms
