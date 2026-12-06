<?php

namespace App\Services\GroupPolicy\Setup;

/**
 * Directory changes of the automatic Samba AD setup, made with a domain administrator's login that is used for this one run
 * and never stored. Passwords are set over the encrypted LDAP connection (unicodePwd), so they never appear on a command line.
 * Tests bind Tests\Support\FakeSambaDirectoryAdmin.
 */
interface SambaDirectoryAdmin
{
    public function open(string $adminUser, #[\SensitiveParameter] string $adminPassword): void;

    /** Creates the OU when it is missing. Returns true when it was created. */
    public function ensureOu(string $dn, string $description): bool;

    /**
     * Creates the account in the OU, or resets the password of the existing one; the password never expires.
     *
     * @return array{dn:string,sid:string,created:bool}
     */
    public function ensureAccount(string $sam, string $ouDn, string $description, #[\SensitiveParameter] string $password): array;

    /** Creates a global security group when it is missing. Returns true when it was created. */
    public function ensureGroup(string $dn, string $sam, string $description): bool;

    /** The schemaIDGUID of an attribute (by lDAPDisplayName) as 8-4-4-4-12 text, or null when the schema has no such attribute. */
    public function schemaGuid(string $attribute): ?string;

    /**
     * DNs of the user accounts below the OU (subtree).
     *
     * @return list<string>
     */
    public function usersIn(string $ouDn): array;

    /** Adds the member to the group (by sAMAccountName); nothing happens when it is already a member. */
    public function addToGroup(string $groupSam, string $memberDn): void;

    /** The account's SID (S-1-5-21-…), or null when there is no such account. */
    public function accountSid(string $sam): ?string;

    /** Deletes the account only when it sits in the OU and its description starts with the prefix DMS gave it. */
    public function deleteDmsAccount(string $sam, string $ouDn, string $descriptionPrefix): bool;

    public function close(): void;
}
