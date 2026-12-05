// COM in-proc server entry points. There is intentionally NO DllRegisterServer / DllUnregisterServer export: registration is done only by the
// DMS agent or the lab scripts (see register/), never by regsvr32, so that nothing can register this DLL by accident.
#include <windows.h>
#include <unknwn.h>

#include <new>

#include "Clsid.h"
#include "Dll.h"
#include "Provider.h"
#include "ProviderFilter.h"

namespace {

volatile LONG g_objects = 0;
volatile LONG g_locks = 0;

template <typename T>
HRESULT CreateObject(REFIID riid, void** ppv) {
    T* object = new (std::nothrow) T();
    if (!object) return E_OUTOFMEMORY;
    HRESULT hr = object->QueryInterface(riid, ppv);
    object->Release();
    return hr;
}

// One factory class for both COM classes of this DLL: the provider and the filter.
class DmsClassFactory final : public IClassFactory {
public:
    using CreateFn = HRESULT (*)(REFIID, void**);
    explicit DmsClassFactory(CreateFn create) : create_(create) {}

    IFACEMETHODIMP_(ULONG) AddRef() override { return static_cast<ULONG>(InterlockedIncrement(&refs_)); }
    IFACEMETHODIMP_(ULONG) Release() override {
        LONG n = InterlockedDecrement(&refs_);
        if (n == 0) delete this;
        return static_cast<ULONG>(n);
    }
    IFACEMETHODIMP QueryInterface(REFIID riid, void** ppv) override {
        if (!ppv) return E_POINTER;
        *ppv = nullptr;
        if (IsEqualIID(riid, IID_IUnknown) || IsEqualIID(riid, IID_IClassFactory)) {
            *ppv = static_cast<IClassFactory*>(this);
            AddRef();
            return S_OK;
        }
        return E_NOINTERFACE;
    }
    IFACEMETHODIMP CreateInstance(IUnknown* outer, REFIID riid, void** ppv) override {
        try {
            if (!ppv) return E_POINTER;
            *ppv = nullptr;
            if (outer) return CLASS_E_NOAGGREGATION;
            return create_(riid, ppv);
        } catch (...) {
            return E_FAIL;
        }
    }
    IFACEMETHODIMP LockServer(BOOL lock) override {
        if (lock) InterlockedIncrement(&g_locks);
        else InterlockedDecrement(&g_locks);
        return S_OK;
    }

private:
    ~DmsClassFactory() = default;

    CreateFn create_;
    LONG refs_ = 1;
};

}  // namespace

namespace dms {
void DllAddObject() { InterlockedIncrement(&g_objects); }
void DllReleaseObject() { InterlockedDecrement(&g_objects); }
}  // namespace dms

BOOL APIENTRY DllMain(HMODULE module, DWORD reason, LPVOID) {
    if (reason == DLL_PROCESS_ATTACH) DisableThreadLibraryCalls(module);
    return TRUE;
}

STDAPI DllGetClassObject(REFCLSID rclsid, REFIID riid, void** ppv) {
    try {
        if (!ppv) return E_POINTER;
        *ppv = nullptr;
        DmsClassFactory::CreateFn create = nullptr;
        if (IsEqualCLSID(rclsid, CLSID_DmsCredentialProvider)) create = &CreateObject<dms::DmsProvider>;
        else if (IsEqualCLSID(rclsid, CLSID_DmsCredentialFilter)) create = &CreateObject<dms::DmsProviderFilter>;
        else return CLASS_E_CLASSNOTAVAILABLE;
        DmsClassFactory* factory = new (std::nothrow) DmsClassFactory(create);
        if (!factory) return E_OUTOFMEMORY;
        HRESULT hr = factory->QueryInterface(riid, ppv);
        factory->Release();
        return hr;
    } catch (...) {
        return E_FAIL;
    }
}

STDAPI DllCanUnloadNow() {
    return (g_objects == 0 && g_locks == 0) ? S_OK : S_FALSE;
}
