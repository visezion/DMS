<?php

declare(strict_types=1);

namespace App\Services\Printing\Server;

use InvalidArgumentException;
use phpseclib4\Crypt\EC;
use phpseclib4\Crypt\PublicKeyLoader;
use Throwable;

/**
 * Generates the key pair DMS uses to manage queues and the ready-to-paste bash script that prepares an Ubuntu print server
 * (CUPS, optional Samba printing, a dedicated SSH user in lpadmin without sudo, the DMS public key). Everything the admin types is
 * validated first and then written as a single-quoted shell word, so a hostile value can neither run nor be misread.
 */
final class PrintServerSetupScript
{
    public const DEFAULT_USER = 'dms-print';

    /** Users that must never be created or reused by the script. */
    private const RESERVED_USERS = ['root', 'daemon', 'bin', 'sys', 'sync', 'games', 'man', 'lp', 'mail', 'news', 'uucp', 'proxy', 'www-data', 'backup', 'list', 'irc', 'nobody', 'sshd', 'cups-pk-helper', 'lpadmin', 'sudo', 'admin'];

    /**
     * A new ed25519 key pair in OpenSSH format. The private key is only ever returned to the caller that stores it encrypted.
     *
     * @return array{private:string,public:string}
     */
    public static function newKeyPair(): array
    {
        $key = EC::createKey('Ed25519');

        return [
            'private' => $key->toString('OpenSSH'),
            'public' => $key->getPublicKey()->toString('OpenSSH', ['comment' => 'dms-print-queue-manager']),
        ];
    }

    /** The public key (one line) of a stored private key, or null when it cannot be read. */
    public static function publicKeyOf(string $privateKey): ?string
    {
        if (trim($privateKey) === '') {
            return null;
        }
        try {
            $loaded = PublicKeyLoader::load($privateKey);
            $public = method_exists($loaded, 'getPublicKey') ? $loaded->getPublicKey() : $loaded;

            return trim($public->toString('OpenSSH', ['comment' => 'dms-print-queue-manager']));
        } catch (Throwable) {
            return null;
        }
    }

    public static function validUser(string $user): bool
    {
        return preg_match('/^[a-z_][a-z0-9_-]{0,31}$/D', $user) === 1 && ! in_array($user, self::RESERVED_USERS, true);
    }

    /** IPv4 network in CIDR form, prefix 8-32, no host bits, not 0.x, loopback or multicast; returns the normalised text or null. */
    public static function normaliseSubnet(string $subnet): ?string
    {
        if (preg_match('/^(\d{1,3})\.(\d{1,3})\.(\d{1,3})\.(\d{1,3})\/(\d{1,2})$/D', trim($subnet), $m) !== 1) {
            return null;
        }
        foreach ([1, 2, 3, 4] as $i) {
            if ((int) $m[$i] > 255 || (strlen($m[$i]) > 1 && $m[$i][0] === '0')) {
                return null;
            }
        }
        $prefix = (int) $m[5];
        if ($prefix < 8 || $prefix > 32) {
            return null; // /0-/7 would share printers with a large part of the internet
        }

        $first = (int) $m[1];
        if ($first === 0 || $first === 127 || $first >= 224) {
            return null; // "this network", loopback, multicast and reserved ranges are never a PC subnet
        }
        $address = ($first << 24) | ((int) $m[2] << 16) | ((int) $m[3] << 8) | (int) $m[4];
        $mask = $prefix === 32 ? 0xFFFFFFFF : ((0xFFFFFFFF << (32 - $prefix)) & 0xFFFFFFFF);
        if (($address & $mask) !== $address) {
            return null; // host bits set: 192.168.10.5/24 is not a network address
        }

        return (int) $m[1].'.'.(int) $m[2].'.'.(int) $m[3].'.'.(int) $m[4].'/'.$prefix;
    }

    /** A valid one-line OpenSSH ed25519 public key. */
    public static function validPublicKey(string $key): bool
    {
        return preg_match('/^ssh-ed25519 AAAA[A-Za-z0-9+\/]{40,200}={0,2}( [A-Za-z0-9._-]{1,64})?$/D', $key) === 1;
    }

    /** One shell word in single quotes (a single quote inside becomes '\'' ). */
    public static function quote(string $value): string
    {
        return "'".str_replace("'", "'\\''", $value)."'";
    }

    /**
     * @param  array{user:string,subnet:string,public_key:string,samba:bool,dms_host?:string}  $o
     *
     * @throws InvalidArgumentException naming the first invalid value
     */
    public static function build(array $o): string
    {
        $user = (string) ($o['user'] ?? '');
        if (! self::validUser($user)) {
            throw new InvalidArgumentException('The user name must be 1-32 lowercase letters, digits, - or _, start with a letter or _, and not be a system account.');
        }
        $subnet = self::normaliseSubnet((string) ($o['subnet'] ?? ''));
        if ($subnet === null) {
            throw new InvalidArgumentException('The subnet must be a network address like 192.168.10.0/24 (prefix 8 to 32, no host part).');
        }
        $dmsHost = trim((string) ($o['dms_host'] ?? ''));
        if ($dmsHost !== '' && filter_var($dmsHost, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            throw new InvalidArgumentException('The DMS server address must be one IPv4 address such as 192.168.1.5.');
        }
        $publicKey = trim((string) ($o['public_key'] ?? ''));
        if (! self::validPublicKey($publicKey)) {
            throw new InvalidArgumentException('Generate the DMS key for this print server first.');
        }
        $samba = (bool) ($o['samba'] ?? false);

        $script = self::HEADER
            .'DMS_USER='.self::quote($user)."\n"
            .'DMS_SUBNET='.self::quote($subnet)."\n"
            .'DMS_HOST='.self::quote($dmsHost)."\n"
            .'DMS_PUBKEY='.self::quote('restrict '.$publicKey)."\n"
            .'DMS_SAMBA='.($samba ? '1' : '0')."\n\n"
            .self::BODY_CUPS;
        if ($samba) {
            $script .= self::BODY_SAMBA;
        }

        return $script.self::FOOTER;
    }

    private const HEADER = <<<'BASH'
#!/usr/bin/env bash
# Prepares this Ubuntu 22.04 / 24.04 server as a print server for DMS. Generated by DMS; read it before you run it.
# Run it once as root:  sudo bash prepare-print-server.sh
# Join the server to your domain yourself first if you want domain accounts (DMS does not need it for printing).
set -euo pipefail
umask 022
if [ "$(id -u)" -ne 0 ]; then echo "Run this script as root (sudo bash $0)." >&2; exit 1; fi
. /etc/os-release
case "${VERSION_ID:-}" in 22.04|24.04) ;; *) echo "This script is written for Ubuntu 22.04 or 24.04 (found ${PRETTY_NAME:-unknown})." >&2; exit 1 ;; esac

# Values chosen in DMS (validated there, quoted here):

BASH;

    private const BODY_CUPS = <<<'BASH'
export DEBIAN_FRONTEND=noninteractive
apt-get update -y
apt-get install -y cups cups-client cups-filters openssh-server

# 1. A dedicated user that may manage queues (lpadmin) and nothing else: no sudo, no password, key only.
if ! id "$DMS_USER" >/dev/null 2>&1; then
    adduser --disabled-password --gecos "DMS print queue manager" "$DMS_USER"
fi
if id -nG "$DMS_USER" | tr ' ' '\n' | grep -qx -e sudo -e admin; then
    echo "The user $DMS_USER is in the sudo group. Use a user without sudo." >&2; exit 1
fi
usermod -aG lpadmin "$DMS_USER"
USER_HOME="$(getent passwd "$DMS_USER" | cut -d: -f6)"
install -d -m 700 -o "$DMS_USER" -g "$DMS_USER" "$USER_HOME/.ssh"
printf '%s\n' "$DMS_PUBKEY" > "$USER_HOME/.ssh/authorized_keys"
chown "$DMS_USER:$DMS_USER" "$USER_HOME/.ssh/authorized_keys"
chmod 600 "$USER_HOME/.ssh/authorized_keys"

# 2. CUPS: shares queues to the subnet only, no remote administration, no browsing of the network.
[ -f /etc/cups/cupsd.conf.dms-original ] || cp -p /etc/cups/cupsd.conf /etc/cups/cupsd.conf.dms-original
cat > /etc/cups/cupsd.conf <<'DMS_CUPSD'
# Written by the DMS print server script. The original is cupsd.conf.dms-original.
LogLevel warn
MaxLogSize 0
Listen 0.0.0.0:631
Listen /run/cups/cups.sock
Browsing No
BrowseLocalProtocols none
WebInterface No
DefaultAuthType Basic
Encryption IfRequested

<Location />
  Order allow,deny
  Allow 127.0.0.1
  Allow @DMS_SUBNET@
  Allow @DMS_HOST@
</Location>
<Location /admin>
  Order allow,deny
</Location>
<Location /admin/conf>
  AuthType Default
  Require user @SYSTEM
  Order allow,deny
</Location>
<Location /admin/log>
  AuthType Default
  Require user @SYSTEM
  Order allow,deny
</Location>
<Policy default>
  JobPrivateAccess default
  JobPrivateValues default
  SubscriptionPrivateAccess default
  SubscriptionPrivateValues default
  <Limit Create-Job Print-Job Print-URI Validate-Job>
    Order deny,allow
  </Limit>
  <Limit Send-Document Send-URI Hold-Job Release-Job Restart-Job Purge-Jobs Set-Job-Attributes Create-Job-Subscription Renew-Subscription Cancel-Subscription Get-Notifications Reprocess-Job Cancel-Current-Job Suspend-Current-Job Resume-Job Cancel-My-Jobs Close-Job CUPS-Move-Job CUPS-Get-Document>
    Require user @OWNER @SYSTEM
    Order deny,allow
  </Limit>
  <Limit CUPS-Add-Modify-Printer CUPS-Delete-Printer CUPS-Add-Modify-Class CUPS-Delete-Class CUPS-Set-Default CUPS-Get-Devices>
    AuthType Default
    Require user @SYSTEM
    Order deny,allow
  </Limit>
  <Limit Pause-Printer Resume-Printer Enable-Printer Disable-Printer Pause-Printer-After-Current-Job Hold-New-Jobs Release-Held-New-Jobs Deactivate-Printer Activate-Printer Restart-Printer Shutdown-Printer Startup-Printer Promote-Job Schedule-Job-After Cancel-Jobs CUPS-Accept-Jobs CUPS-Reject-Jobs>
    AuthType Default
    Require user @SYSTEM
    Order deny,allow
  </Limit>
  <Limit Cancel-Job CUPS-Authenticate-Job>
    Require user @OWNER @SYSTEM
    Order deny,allow
  </Limit>
  <Limit All>
    Order deny,allow
  </Limit>
</Policy>
DMS_CUPSD
sed -i "s|@DMS_SUBNET@|$DMS_SUBNET|g" /etc/cups/cupsd.conf
# The DMS server itself (connection test and SSH) may be outside the PC subnet: allow it explicitly.
if [ -n "$DMS_HOST" ]; then sed -i "s|@DMS_HOST@|$DMS_HOST|g" /etc/cups/cupsd.conf; else sed -i '/@DMS_HOST@/d' /etc/cups/cupsd.conf; fi
cupsd -t -c /etc/cups/cupsd.conf
systemctl enable cups >/dev/null
systemctl restart cups

# 3. Firewall: only when ufw is already active, and only the subnet you chose.
if command -v ufw >/dev/null 2>&1 && ufw status | grep -q "Status: active"; then
    ufw allow from "$DMS_SUBNET" to any port 631 proto tcp
    if [ -n "$DMS_HOST" ]; then
        ufw allow from "$DMS_HOST" to any port 631 proto tcp
        ufw allow from "$DMS_HOST" to any port 22 proto tcp
    fi
fi

BASH;

    private const BODY_SAMBA = <<<'BASH'
# 4. Samba printing: PCs print through \\this-server\queue. Needs the server to be joined to your domain (done by you).
apt-get install -y samba
[ -f /etc/samba/smb.conf.dms-original ] || { [ -f /etc/samba/smb.conf ] && cp -p /etc/samba/smb.conf /etc/samba/smb.conf.dms-original || true; }
cat > /etc/samba/dms-printing.conf <<'DMS_SMB'
load printers = yes
printing = cups
printcap name = cups
rpc_server:spoolss = external
rpc_daemon:spoolssd = fork
DMS_SMB
if [ ! -f /etc/samba/smb.conf ]; then
    printf '[global]\n\tworkgroup = WORKGROUP\n\tserver role = standalone server\n' > /etc/samba/smb.conf
fi
if ! grep -q 'dms-printing.conf' /etc/samba/smb.conf; then
    sed -i '0,/^\[global\]/s||[global]\n\tinclude = /etc/samba/dms-printing.conf|' /etc/samba/smb.conf
fi
if ! grep -qi '^\[printers\]' /etc/samba/smb.conf; then
    printf '\n[printers]\n\tcomment = Printers\n\tpath = /var/tmp\n\tprintable = yes\n\tguest ok = no\n\tbrowseable = no\n\tcreate mask = 0700\n' >> /etc/samba/smb.conf
fi
testparm -s >/dev/null
systemctl restart smbd
if command -v ufw >/dev/null 2>&1 && ufw status | grep -q "Status: active"; then
    ufw allow from "$DMS_SUBNET" to any port 445 proto tcp
fi

BASH;

    private const FOOTER = <<<'BASH'
# Last step: the SSH host key fingerprint. Paste the line below into "SSH host key fingerprint" of the print server in DMS.
[ -f /etc/ssh/ssh_host_ed25519_key.pub ] || ssh-keygen -A
echo
echo "Done. SSH user: $DMS_USER"
echo "SSH host key fingerprint (SHA-256) for DMS:"
ssh-keygen -lf /etc/ssh/ssh_host_ed25519_key.pub -E sha256 | awk '{print $2}'
echo
echo "CUPS certificate (self-signed). Only if you keep 'Use encrypted IPP' on: paste it into 'CA certificate' of this print server in DMS,"
echo "or install it on the PCs. It is a public certificate, not a secret."
CUPS_CRT="$(ls /etc/cups/ssl/*.crt 2>/dev/null | head -n 1 || true)"
if [ -n "$CUPS_CRT" ]; then cat "$CUPS_CRT"; else echo "(CUPS makes it at its first encrypted connection: /etc/cups/ssl/<server name>.crt)"; fi

BASH;
}
