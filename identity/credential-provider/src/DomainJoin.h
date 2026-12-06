#pragma once
// Whether this computer is joined to an Active Directory domain. The tile signs users in to the domain, so on a workgroup computer it has no
// job: the provider then offers no tile and the filter hides nothing, and Windows shows its normal sign-in screen.

namespace dms {

// NetGetJoinInformation == NetSetupDomainName. Any failure counts as "not joined" (the tile steps aside rather than locking users out).
bool IsDomainJoined();

}  // namespace dms
