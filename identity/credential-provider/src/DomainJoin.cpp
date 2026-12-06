#include "DomainJoin.h"

#include <windows.h>
#include <lm.h>

namespace dms {

bool IsDomainJoined() {
    LPWSTR name = nullptr;
    NETSETUP_JOIN_STATUS status = NetSetupUnknownStatus;
    const NET_API_STATUS rc = NetGetJoinInformation(nullptr, &name, &status);
    if (name) NetApiBufferFree(name);
    return rc == NERR_Success && status == NetSetupDomainName;
}

}  // namespace dms
