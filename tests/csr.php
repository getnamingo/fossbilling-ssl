<?php
declare(strict_types=1);
require dirname(__DIR__).'/private/vendor/autoload.php';
require dirname(__DIR__).'/private/Issuer.php';
$dir = $argv[1] ?? __DIR__;
$names = ['example.org'];
$single = file_get_contents($dir.'/single.csr');
$wildcard = file_get_contents($dir.'/wildcard.csr');
$key = Issuer::checkRequest($single,$names);
Issuer::checkRequest($wildcard,['example.org','*.example.org']);
if (is_file($dir.'/ec.csr')) Issuer::checkRequest(file_get_contents($dir.'/ec.csr'),$names);
if (is_file($dir.'/single.pem')) Issuer::checkCertificate(file_get_contents($dir.'/single.pem'),$key,$names);
$raw = base64_decode(preg_replace('/-----[^\r\n]+-----|\s/','',$single),true);
$raw[strlen($raw)-1] = chr(ord($raw[strlen($raw)-1]) ^ 1);
$broken = "-----BEGIN CERTIFICATE REQUEST-----\n".chunk_split(base64_encode($raw),64,"\n")."-----END CERTIFICATE REQUEST-----\n";
foreach ([[$single,['other.org']],[$broken,$names],[$wildcard,$names]] as [$csr,$expected]) {
    try { Issuer::checkRequest($csr,$expected); }
    catch (Throwable) { continue; }
    throw new Exception('Invalid CSR accepted.');
}
echo "CSR checks passed\n";
