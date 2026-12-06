<?php

namespace App\Services\Imaging;

use DOMDocument;
use DOMElement;

/**
 * The per-PC answer file for a generalized image (Windows\Panther\unattend.xml), so the PC comes back as itself without anyone at it:
 *
 *  specialize : computer name; offline domain join (the provisioning blob, no domain password); a SYSTEM command that registers the
 *               DMS\Bootstrap task (re-installs the DMS agent with the rebind token); no automatic device encryption until DMS policy
 *               encrypts with key escrow.
 *  oobeSystem : every OOBE screen hidden; locale; one local administrator ("dmsadmin") with a random one-time password that is
 *               never stored: after the PC re-enrolled, DMS takes the account over with its local-admin password rotation.
 *
 * The local password is written the way Windows expects (base64 of UTF-16 password + "Password", PlainText false): obfuscated, not
 * encrypted, which is why it is single-use and the bootstrap deletes the file at the first start.
 */
class UnattendBuilder
{
    public const LOCAL_ADMIN = 'dmsadmin';

    private const NS = 'urn:schemas-microsoft-com:unattend';
    private const WCM = 'http://schemas.microsoft.com/WMIConfig/2002/State';

    /**
     * @param  array{computer_name:string,odj_blob:?string,local_admin_password:string,bootstrap_path:string,locale?:string,time_zone?:?string,architecture?:string}  $p
     */
    public function build(array $p): string
    {
        $name = strtoupper(trim($p['computer_name']));
        if (preg_match('/^[A-Z0-9-]{1,15}$/', $name) !== 1 || preg_match('/^[0-9]+$/', $name) === 1) {
            throw new ImagingException('The computer name must be 1 to 15 letters, digits or dashes and not only digits.');
        }
        $locale = (string) ($p['locale'] ?? 'en-US');
        if (preg_match('/^[a-z]{2,3}-[A-Z]{2}$/', $locale) !== 1) {
            $locale = 'en-US';
        }
        $arch = ($p['architecture'] ?? 'amd64') === 'arm64' ? 'arm64' : 'amd64';
        if (preg_match('/^[A-Za-z]:\\\\[A-Za-z0-9\\\\ ._-]{1,200}\.ps1$/', $p['bootstrap_path']) !== 1) {
            throw new ImagingException('Invalid bootstrap path.');
        }
        if ($p['odj_blob'] !== null && preg_match('#^[A-Za-z0-9+/]+={0,2}$#', $p['odj_blob']) !== 1) {
            throw new ImagingException('The domain join blob is not valid base64.');
        }

        $doc = new DOMDocument('1.0', 'utf-8');
        $doc->formatOutput = true;
        $root = $doc->createElementNS(self::NS, 'unattend');
        $root->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:wcm', self::WCM);
        $doc->appendChild($root);

        $specialize = $this->settings($doc, $root, 'specialize');
        $shell = $this->component($doc, $specialize, 'Microsoft-Windows-Shell-Setup', $arch);
        $this->el($doc, $shell, 'ComputerName', $name);
        if (! empty($p['time_zone'])) {
            $this->el($doc, $shell, 'TimeZone', (string) $p['time_zone']);
        }
        if ($p['odj_blob'] !== null) {
            $join = $this->component($doc, $specialize, 'Microsoft-Windows-UnattendedJoin', $arch);
            $identification = $this->el($doc, $join, 'Identification');
            $provisioning = $this->el($doc, $identification, 'Provisioning');
            $this->el($doc, $provisioning, 'AccountData', $p['odj_blob']);
        }
        $deployment = $this->component($doc, $specialize, 'Microsoft-Windows-Deployment', $arch);
        $run = $this->el($doc, $deployment, 'RunSynchronous');
        $cmd = $this->el($doc, $run, 'RunSynchronousCommand');
        $cmd->setAttributeNS(self::WCM, 'wcm:action', 'add');
        $this->el($doc, $cmd, 'Order', '1');
        $this->el($doc, $cmd, 'Description', 'DMS: register the first-boot bootstrap');
        $this->el($doc, $cmd, 'Path', 'powershell.exe -NoProfile -ExecutionPolicy Bypass -File "'.$p['bootstrap_path'].'" -Register');
        $encryption = $this->component($doc, $specialize, 'Microsoft-Windows-SecureStartup-FilterDriver', $arch);
        $this->el($doc, $encryption, 'PreventDeviceEncryption', 'true');

        $oobe = $this->settings($doc, $root, 'oobeSystem');
        $intl = $this->component($doc, $oobe, 'Microsoft-Windows-International-Core', $arch);
        foreach (['InputLocale', 'SystemLocale', 'UILanguage', 'UserLocale'] as $field) {
            $this->el($doc, $intl, $field, $locale);
        }
        $shellOobe = $this->component($doc, $oobe, 'Microsoft-Windows-Shell-Setup', $arch);
        $screens = $this->el($doc, $shellOobe, 'OOBE');
        foreach (['HideEULAPage' => 'true', 'HideOEMRegistrationScreen' => 'true', 'HideOnlineAccountScreens' => 'true', 'HideWirelessSetupInOOBE' => 'true', 'HideLocalAccountScreen' => 'true', 'ProtectYourPC' => '3'] as $k => $v) {
            $this->el($doc, $screens, $k, $v);
        }
        $accounts = $this->el($doc, $shellOobe, 'UserAccounts');
        $local = $this->el($doc, $accounts, 'LocalAccounts');
        $account = $this->el($doc, $local, 'LocalAccount');
        $account->setAttributeNS(self::WCM, 'wcm:action', 'add');
        $password = $this->el($doc, $account, 'Password');
        $this->el($doc, $password, 'Value', self::encodePassword($p['local_admin_password']));
        $this->el($doc, $password, 'PlainText', 'false');
        $this->el($doc, $account, 'Description', 'DMS local administrator (rotated by DMS)');
        $this->el($doc, $account, 'DisplayName', self::LOCAL_ADMIN);
        $this->el($doc, $account, 'Group', 'Administrators');
        $this->el($doc, $account, 'Name', self::LOCAL_ADMIN);

        return (string) $doc->saveXML();
    }

    /** Windows answer-file password encoding: base64(UTF-16LE(password . "Password")). */
    public static function encodePassword(string $password): string
    {
        return base64_encode(mb_convert_encoding($password.'Password', 'UTF-16LE', 'UTF-8'));
    }

    /** A random password that meets the Windows complexity rules (upper, lower, digit, symbol). */
    public static function randomPassword(int $length = 24): string
    {
        $sets = ['ABCDEFGHJKLMNPQRSTUVWXYZ', 'abcdefghijkmnopqrstuvwxyz', '23456789', '!#%+-=?@'];
        $all = implode('', $sets);
        $chars = [];
        foreach ($sets as $set) {
            $chars[] = $set[random_int(0, strlen($set) - 1)];
        }
        while (count($chars) < $length) {
            $chars[] = $all[random_int(0, strlen($all) - 1)];
        }
        for ($i = count($chars) - 1; $i > 0; $i--) {
            $j = random_int(0, $i);
            [$chars[$i], $chars[$j]] = [$chars[$j], $chars[$i]];
        }

        return implode('', $chars);
    }

    private function settings(DOMDocument $doc, DOMElement $root, string $pass): DOMElement
    {
        $s = $doc->createElementNS(self::NS, 'settings');
        $s->setAttribute('pass', $pass);
        $root->appendChild($s);

        return $s;
    }

    private function component(DOMDocument $doc, DOMElement $settings, string $name, string $arch): DOMElement
    {
        $c = $doc->createElementNS(self::NS, 'component');
        foreach (['name' => $name, 'processorArchitecture' => $arch, 'publicKeyToken' => '31bf3856ad364e35', 'language' => 'neutral', 'versionScope' => 'nonSxS'] as $k => $v) {
            $c->setAttribute($k, $v);
        }
        $settings->appendChild($c);

        return $c;
    }

    private function el(DOMDocument $doc, DOMElement $parent, string $name, ?string $text = null): DOMElement
    {
        $e = $doc->createElementNS(self::NS, $name);
        if ($text !== null) {
            $e->appendChild($doc->createTextNode($text));
        }
        $parent->appendChild($e);

        return $e;
    }
}
