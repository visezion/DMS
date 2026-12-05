# Signing the DMS Freeze driver: what the owner has to do

`DmsFreezeFlt.sys` built by `build.ps1` is **unsigned or test-signed**. A test signature loads only on a machine with test signing on, which
needs Secure Boot off: a disposable development VM and nothing else (section 7). A driver that loads on ordinary university PCs, with Secure
Boot and memory integrity on, needs a Microsoft signature, and only the university (a legal entity) can obtain one. This file is the exact
sequence. Nothing in it can be done by the build or by the engine; what the build does is produce the files at the right steps
(`-SubmissionCab`, `-ReleaseSignThumbprint`).

Background and the policy discussion are in `docs/DRIVER_DESIGN.md` section 9. Microsoft's pages change; where this file says "check", check.

## 1. Buy an EV code-signing certificate

- Who: the university, as the legal entity, through procurement. The certificate is issued to the organisation after identity checks (it
  can take days to weeks) and comes on a **hardware token** or in a **cloud HSM**; the private key is not exportable. That is why the build
  takes a certificate *thumbprint*, never a `.pfx`.
- From: a certification authority Microsoft lists for the Hardware Dev Center: Certum, DigiCert, GlobalSign, IdenTrust, Sectigo, SSL.com.
  Ask for an **EV code-signing** certificate, SHA-256. Keep the token with the person who will sign; plan a second token or a backup
  process (a lost token means buying again and re-registering the new certificate).
- Requirement source: "To submit binaries for attestation signing, your Hardware Dev Center dashboard account must have at least one EV
  certificate associated with it" (the same for HLK submissions).
  https://learn.microsoft.com/en-us/windows-hardware/drivers/dashboard/code-signing-reqs

## 2. Register in the Hardware Dev Center (Partner Center)

1. An Entra ID tenant of the university with a **global administrator** who will do the registration.
2. Register for the **Windows Hardware Program** in Partner Center, verify the company (legal contact; a D-U-N-S number speeds it up) and
   accept the program agreements. Weeks, not days, are normal.
3. Upload the EV certificate to the account: Partner Center signs a small file with the token to prove ownership; follow the dashboard's
   steps on the machine that has the token.
   https://learn.microsoft.com/en-us/windows-hardware/drivers/dashboard/hardware-program-register
4. Give the people who will submit the *Submit* role (and nobody else).

## 3. Sign the submission CAB

On the machine that has the token, with the files from the build (`<OutDir>\package\Release` and `<OutDir>\submission`):

```powershell
.\build.ps1 -WdkPackages F:\wdk\packages -OutDir F:\wdk\out -Analyze -SubmissionCab `
    -ReleaseSignThumbprint <40 hex digits, the EV certificate's SHA-1 thumbprint> `
    -TimestampUrl http://timestamp.digicert.com
```

- `-SubmissionCab` writes `<OutDir>\submission\DmsFreezeFlt-<version>.cab`: the folder `DmsFreezeFlt\` with `DmsFreezeFlt.sys`,
  `DmsFreezeFlt.inf`, `DmsFreezeFlt.pdb` (made with `makecab` from a generated `DmsFreezeFlt.ddf` that sits next to it, so the layout can be
  reviewed). There is no catalog in it: Microsoft creates and signs the catalog.
- `-ReleaseSignThumbprint` runs `signtool sign /sha1 <thumbprint> /fd sha256 /tr <timestamp URL> /td sha256` over the `.sys`, the `.cat` and,
  with `-SubmissionCab`, the CAB (the token asks for its PIN: that is expected). The CAB signature is what Partner Center checks against
  the certificate you registered. The command needs a signtool that is allowed to use the token (the CA's token software installed).
  https://learn.microsoft.com/en-us/windows/win32/seccrypto/signtool
- Check the layout against the current instructions before the first submission ("Create a CAB file for submission" in the Hardware Dev
  Center documentation); the layout above is what the documentation described when this was written, and it was not submitted by us.

## 4. Submit for attestation signing

1. Partner Center, Hardware, *Submit new hardware*; upload the signed CAB; name the product; choose the Windows versions
   (Windows 10 and Windows 11 client, x64) and the "attestation" signing option for a driver without HLK results.
2. Wait for the signing (minutes to hours). Download the returned package: the signed `.sys` (embedded Microsoft signature), the
   catalog `.cat` signed by Microsoft, the INF.
   https://learn.microsoft.com/en-us/windows-hardware/drivers/dashboard/code-signing-attestation
3. **Limits you must know** (from that page): attestation signing is "for testing purposes only"; the result is not Windows Certified and
   cannot be published to Windows Update for retail audiences; Windows Server 2016 and later do not accept attested device and filter
   driver submissions. Since April 2026 the Windows driver policy no longer trusts cross-signed certificate authorities by default; **it is
   not documented** whether an attestation-signed, non-certified driver loads on retail Windows 11 once that enforces, so test the
   returned package on a validation VM (step 5) before relying on it.
   https://support.microsoft.com/windows/the-windows-driver-policy-ecd2a78c-750c-415d-93f2-e37302ce0443

## 5. Verify the returned package

On a **validation VM** (Secure Boot on, memory integrity on, no test signing, snapshot first), never on a development VM and never first on
a real computer:

```powershell
signtool verify /v /kp /pa .\DmsFreezeFlt.sys            # kernel-mode policy, Authenticode: the chain must end in a Microsoft root
signtool verify /v /kp /c .\DmsFreezeFlt.cat .\DmsFreezeFlt.sys   # the catalog covers the binary
pnputil /add-driver .\DmsFreezeFlt.inf /install          # must succeed without a test certificate in any store
fsutil bypassio state /v C:                              # after the filter is configured: BypassIO must be off for a protected volume
```

Then run the engine's own checks (`docs/TEST_PLAN.md`): protocol 3 status, a secondary volume frozen and restored, and with the system
volume only on the snapshot VM. Also check `bcdedit /enum {current}` shows no `testsigning` and `Confirm-SecureBootUEFI` is true.

## 6. HLK / WHCP (production) and the non-Microsoft alternative

**HLK (Windows Certified, the route for anything beyond a pilot).** The Windows Hardware Lab Kit: a controller and studio on a dedicated
machine, a client per test system (Secure Boot on a client "can cause the HLK Client installation to fail", so HLK clients are prepared
separately), the *software device* target for filter drivers, and the HyperVisor Code Integrity (HVCI) readiness test (this driver has no
section that is both writable and executable and uses non-executable pool, checked by `build.ps1`). The result package is signed with the
EV certificate and uploaded; Microsoft then signs the driver with the WHCP signature. Budget for failures: the driver's boot-start, paging
and power handling are exactly what HLK probes. Notes for the HLK run:
- It needs the Driver Verifier clean runs of `scripts\Enable-Verifier.ps1` (standard flags, I/O verification) recorded first.
- A frozen system volume refuses paging, hibernation and dump files by design (DRIVER_DESIGN.md section 16): a device-usage test on a
  *protected* volume expects failure; run the HLK with the filter attached to a volume that is thawed.
- Keep the HLK results with the submission; they decide whether Windows Update distribution is possible.
  https://learn.microsoft.com/en-us/windows-hardware/test/hlk/ ,
  https://learn.microsoft.com/en-us/windows-hardware/drivers/dashboard/hardware-submission-create

**Custom Kernel Signers (App Control for Business), the non-Microsoft alternative. Honest assessment: hard.** A private fleet can trust a
driver signed by the university's own certificate instead of Microsoft's, by deploying a *signed* App Control policy that adds the
university's CA as a custom kernel signer. It needs: Secure Boot on; the policy signed with a certificate the university controls and
its supplemental/"signed policy" mechanism understood (a mistake can make machines fail to boot a protected configuration, and signed policies
are deliberately hard to remove); a Windows version and update level that supports custom kernel signers (check the page for the
current requirement; it was described as Windows 11 24H2 with the April 2026 update, and installed on a clean installation, when
the design was written); the driver signed with that certificate (an EV certificate is *not* needed for this route, an ordinary
code-signing certificate from the university's own PKI is enough); and a way to deploy the policy (Intune, Group Policy, SCCM) to every
machine **before** the driver. It does not work for machines the university does not manage, it does not help for HLK or Windows Update,
and it adds an operational burden (policy lifetime, rotation). Use it only for a managed fleet where Microsoft signing is not possible.
https://learn.microsoft.com/en-us/windows/security/application-security/application-control/app-control-for-business/design/custom-kernel-signers

## 7. Why test signing is lab-only

Test signing (`bcdedit /set testsigning on`) turns off Windows' check that a kernel driver has a Microsoft-trusted signature. It works
only with Secure Boot off, which also removes the boot-chain protection that the rest of the university's security assumes; it shows a
watermark; it lets *any* test-signed driver load, including malicious ones. A test-signed build also carries a certificate that anyone
with the `.pfx` (kept out of the repository) can use. So:
- the test certificate goes only into the Root and TrustedPublisher stores of disposable development VMs (`BUILD.md` section 3);
- a test-signed `.sys` is never copied to a real computer, never put in a release (a package built with a test signature is labelled `"signing": "test"` in
  the engine's `driver.json`, and that label must never be changed to make it look releasable);
- `DRIVER_DESIGN.md` section 12 (forbidden techniques) lists weakening code integrity as forbidden for the product, and Microsoft's Driver
  Security Checklist says test code must not be production-signed.
  https://learn.microsoft.com/en-us/windows-hardware/drivers/install/the-testsigning-boot-configuration-option

## 8. Checklist for the owner

- [ ] EV certificate bought, token in hand, backup plan written.
- [ ] Hardware Dev Center account registered, company verified, certificate uploaded, submitters assigned.
- [ ] `build.ps1 -SubmissionCab -ReleaseSignThumbprint ...` produces a signed CAB.
- [ ] Attestation submission accepted, package downloaded, verified on a validation VM (Secure Boot on, memory integrity on).
- [ ] The April 2026 policy question answered by that test, written into `docs/KNOWN_LIMITATIONS.md`.
- [ ] HLK controller and clients prepared for the production route, or the custom-kernel-signer route decided with IT.
