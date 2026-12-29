<?php
declare(strict_types=1);

function sql(PDO $db, string $query, array $params = []): PDOStatement
{
    $q = $db->prepare($query);
    $q->execute($params);
    return $q;
}

// Only the CLI reads the private DNS snapshot. Recheck both orders before sensitive steps.
function authorized(PDO $db, array $job): array
{
    $row = sql($db,<<<'SQL'
SELECT d.config FROM service_ssl s
JOIN client_order so ON so.service_type='ssl' AND so.service_id=s.id AND so.client_id=s.client_id AND so.status='active' AND (so.expires_at IS NULL OR so.expires_at>NOW())
JOIN service_dns d ON d.id=s.dns_id AND d.client_id=s.client_id AND d.domain_name=s.domain_name
JOIN client_order doo ON doo.service_type='dns' AND doo.service_id=d.id AND doo.client_id=d.client_id AND doo.status='active' AND (doo.expires_at IS NULL OR doo.expires_at>NOW())
JOIN client c ON c.id=s.client_id AND c.status='active'
WHERE s.id=? AND s.client_id=? AND s.dns_id=? AND s.domain_name=? AND s.wildcard=? AND s.phase='working' AND s.requested=?
AND (SELECT COUNT(DISTINCT name) FROM extension WHERE type='mod' AND status='installed' AND name IN ('servicessl','servicedns'))=2
SQL, [$job['id'],$job['client_id'],$job['dns_id'],$job['domain_name'],$job['wildcard'],$job['requested']])->fetchColumn();
    $cfg = $row ? json_decode($row,true,32,JSON_THROW_ON_ERROR) : null;
    if (($cfg['_provisioned'] ?? false) !== true || ($cfg['domain_name'] ?? '') !== $job['domain_name'] ||
        !filter_var($job['domain_name'],FILTER_VALIDATE_DOMAIN,FILTER_FLAG_HOSTNAME) ||
        !str_contains($job['domain_name'],'.') || filter_var($job['domain_name'],FILTER_VALIDATE_IP)) {
        throw new RuntimeException('Inactive or changed service.');
    }
    return $cfg;
}

function processJob(PDO $db, array $settings, array $job): bool
{
    $issuer = new Issuer();
    $id = (int)$job['id'];
    $when = (int)$job['requested'];
    // Keep the CSR in memory only once the CLI has claimed it.
    if (sql($db,"UPDATE service_ssl SET phase='working',csr=NULL,updated_at=NOW()
        WHERE id=? AND requested=? AND phase='queued'",[$id,$when])->rowCount() !== 1) return true;
    try {
        $authorize = static fn()=>authorized($db,$job);
        $authorize();
        $result = $issuer->issue($job,$settings,$authorize);
        $issuer->stage = 'access';
        $authorize();
        $done = sql($db,"UPDATE service_ssl SET phase='issued',certificate=?,fullchain=?,chain=?,valid_until=?,
            staging=?,message=NULL,updated_at=NOW() WHERE id=? AND requested=? AND phase='working'",
            [...$result,(int)$settings['staging'],$id,$when]);
        if ($done->rowCount() !== 1) throw new RuntimeException('Order changed.');
        echo "SSL service #$id issued.\n";
        return true;
    } catch (Throwable $e) {
        $message = match ($issuer->stage) {
            'access'=>'Check that your SSL and original DNS Hosting services are both active.',
            'csr'=>'Use a signed PEM CSR with exactly the requested DNS names in its SAN field. Check the key type.',
            'dns'=>'DNS verification failed. Check delegation and allow time for DNS changes to propagate.',
            'cleanup'=>'DNS cleanup needs attention. Contact support before retrying.',
            default=>'The certificate authority could not complete issuance. Contact support before retrying.',
        };
        sql($db,"UPDATE service_ssl SET phase='failed',csr=NULL,message=?,updated_at=NOW()
            WHERE id=? AND requested=? AND phase='working'",[$message,$id,$when]);
        // Do not log provider messages, request URLs, stack traces or credentials.
        fwrite(STDERR,"SSL service #$id failed at ".$issuer->stage.' ('.get_class($e).', code '.(int)$e->getCode().").\n");
        return false;
    }
}

