#pragma once
// The pure decision of the credential provider filter (university_only mode): which providers may stay on the screen.
#include <windows.h>
#include <credentialprovider.h>

#include <cstddef>

namespace dms {

// True for the three screens the filter may touch: sign-in, unlock and change password. CPUS_CREDUI (UAC / credential prompts) and anything else: false.
bool IsFilteredUsage(CREDENTIAL_PROVIDER_USAGE_SCENARIO usage);

// Writes allow[0..count) (TRUE = keep the provider) and returns true when the list was actually filtered.
// Everything stays allowed unless universityOnly && IsFilteredUsage(usage) && !remoteSession && !safeMode and `ours` is in clsids (the screen is never left empty).
// When filtering, every provider except `ours` is denied.
bool ComputeFilterAllow(CREDENTIAL_PROVIDER_USAGE_SCENARIO usage, bool remoteSession, bool safeMode, bool universityOnly, const GUID* clsids, size_t count,
                        const GUID& ours, BOOL* allow);

}  // namespace dms
