<?php

namespace App\Services\GroupPolicy;

/**
 * The Group Policy changes samba-tool 4.19 cannot make: rename (displayName), computer/user parts on or off (flags), link order
 * (the container's whole gPLink), the WMI filter of a GPO (gPCWQLFilter) and WMI filter objects themselves. Each write replaces the exact old value, so a change made by someone else in the
 * meantime makes it fail instead of being overwritten. Tests bind Tests\Support\FakeGpoLdapWriter.
 */
interface GpoLdapWriter
{
    public function replace(string $dn, string $attribute, ?string $oldValue, ?string $newValue): void;

    /**
     * Removes an incomplete GPO object (CN={GUID},CN=Policies,CN=System,…) and its children from the directory. Only for GPOs
     * samba-tool cannot delete because a failed create left them without a name.
     */
    public function deleteIncompleteGpo(string $dn): void;

    /**
     * Adds a WMI filter (an msWMI-Som object directly under CN=SOM,CN=WMIPolicy,CN=System) with exactly these attributes. Only
     * the msWMI attributes, objectClass, instanceType and showInAdvancedViewOnly are accepted.
     *
     * @param  array<string,string>  $attributes
     */
    public function addWmiFilter(string $dn, array $attributes): void;

    /** Removes a WMI filter object (same DN rule as addWmiFilter). */
    public function deleteWmiFilter(string $dn): void;

    /** Binds once as the Group Policy admin with this password and unbinds (the per-session unlock checks the password). */
    public function verifyLogin(#[\SensitiveParameter] string $password): void;
}
