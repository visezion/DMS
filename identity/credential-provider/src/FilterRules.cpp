#include "FilterRules.h"

namespace dms {

bool IsFilteredUsage(CREDENTIAL_PROVIDER_USAGE_SCENARIO usage) {
    return usage == CPUS_LOGON || usage == CPUS_UNLOCK_WORKSTATION || usage == CPUS_CHANGE_PASSWORD;
}

bool ComputeFilterAllow(CREDENTIAL_PROVIDER_USAGE_SCENARIO usage, bool remoteSession, bool safeMode, bool universityOnly, const GUID* clsids, size_t count,
                        const GUID& ours, BOOL* allow) {
    if (!allow) return false;
    for (size_t i = 0; i < count; ++i) allow[i] = TRUE;
    if (!clsids || count == 0) return false;
    if (!universityOnly || !IsFilteredUsage(usage) || remoteSession || safeMode) return false;

    bool haveOurs = false;
    for (size_t i = 0; i < count; ++i) {
        if (IsEqualGUID(clsids[i], ours)) { haveOurs = true; break; }
    }
    if (!haveOurs) return false;  // never leave the screen empty

    for (size_t i = 0; i < count; ++i) allow[i] = IsEqualGUID(clsids[i], ours) ? TRUE : FALSE;
    return true;
}

DWORD DefaultCredentialIndex(bool haveCredential, bool universityOnly) {
    return haveCredential && universityOnly ? 0 : CREDENTIAL_PROVIDER_NO_DEFAULT;
}

}  // namespace dms
