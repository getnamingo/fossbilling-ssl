<?php
declare(strict_types=1);

namespace Box\Mod\Servicessl;

use FOSSBilling\InformationException as Problem;
use RedBeanPHP\OODBBean;

final class Service implements \FOSSBilling\InjectionAwareInterface
{
    protected ?\Pimple\Container $di = null;
    public function setDi(\Pimple\Container $di): void { $this->di = $di; }
    public function getDi(): ?\Pimple\Container { return $this->di; }

    private function ready(): void
    {
        if (\FOSSBilling\Version::VERSION !== '0.8.9') {
            throw new Problem('This SSL module requires the FOSSBilling 0.8.9 release.');
        }
        if (!$this->di['mod_service']('extension')->isExtensionActive('mod', 'servicedns')) {
            throw new Problem('Install and activate the DNS Hosting Product extension first.');
        }
    }

    public function install(): bool
    {
        $this->ready();
        $dns = $this->di['mod']('servicedns')->getManifest();
        if (version_compare((string)($dns['version'] ?? '0'), '1.2.8', '<')) {
            throw new Problem('Update DNS Hosting to 1.2.8 or later and run its migration first.');
        }
        $this->di['pdo']->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS service_ssl (
 id BIGINT AUTO_INCREMENT PRIMARY KEY,
 client_id BIGINT NOT NULL,
 dns_id BIGINT NOT NULL,
 domain_name VARCHAR(253) CHARACTER SET ascii NOT NULL,
 wildcard TINYINT NOT NULL DEFAULT 0,
 phase VARCHAR(20) NOT NULL DEFAULT 'idle',
 csr TEXT NULL,
 requested BIGINT NOT NULL DEFAULT 0,
 message VARCHAR(250) NULL,
 certificate TEXT NULL,
 fullchain TEXT NULL,
 chain TEXT NULL,
 valid_until BIGINT NULL,
 staging TINYINT NULL,
 created_at DATETIME NOT NULL,
 updated_at DATETIME NOT NULL,
 INDEX ssl_queue (phase,requested),
 INDEX ssl_zone (dns_id,requested)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
SQL);
        return true;
    }

    public function uninstall(): bool
    {
        // Preserve order references and issued certificates across reinstalls.
        $this->di['pdo']->exec("UPDATE service_ssl SET csr=NULL,phase='idle' WHERE phase IN ('queued','working')");
        return true;
    }

    private function query(string $sql, array $bind): object
    {
        $q = $this->di['pdo']->prepare($sql);
        $q->execute($bind);
        return $q;
    }

    public function zones(int $client): array
    {
        $this->ready();
        if ($client < 1) return [];
        return $this->query(<<<'SQL'
SELECT DISTINCT d.id,d.domain_name FROM service_dns d
JOIN client_order o ON o.service_id=d.id AND o.client_id=d.client_id
WHERE o.service_type='dns' AND o.status='active' AND (o.expires_at IS NULL OR o.expires_at>NOW()) AND d.client_id=?
AND JSON_UNQUOTE(JSON_EXTRACT(d.config,'$._provisioned'))='true'
ORDER BY d.domain_name
SQL, [$client])->fetchAll(\PDO::FETCH_ASSOC);
    }

    private function zone(int $client, string $domain): int
    {
        foreach ($this->zones($client) as $row) {
            if (strtolower($row['domain_name']) === $domain) return (int)$row['id'];
        }
        throw new Problem('Order and activate DNS Hosting for this domain in your account first.');
    }

    private function domain(mixed $raw): string
    {
        $name = is_string($raw) ? strtolower(rtrim(trim($raw), '.')) : '';
        if (function_exists('idn_to_ascii')) $name = idn_to_ascii($name, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46) ?: '';
        if (!str_contains($name, '.') || strlen($name) > 237 || filter_var($name, FILTER_VALIDATE_IP)
            || !filter_var($name, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)) {
            throw new Problem('Select a valid hosted DNS domain.');
        }
        return $name;
    }

    public function clientSettableConfigKeys(): array { return ['domain_name','wildcard','period','quantity']; }

    public function attachOrderConfig($product, array $data): array
    {
        return [
            'domain_name' => $this->domain($data['domain_name'] ?? ''),
            'wildcard' => in_array($data['wildcard'] ?? 0, [1,'1',true], true) ? 1 : 0,
            'quantity' => 1,
        ] + array_intersect_key($data, ['period'=>true]);
    }

    public function validateOrderData(array $data): void
    {
        $id = (int)$this->di['session']->get('client_id');
        if (!$id) throw new Problem('Sign in to select an active DNS Hosting service.');
        $this->zone($id, $this->domain($data['domain_name'] ?? ''));
    }

    public function getCartProductTitle($product, array $data): string { return $this->generateOrderTitle($data); }
    public function generateOrderTitle(array $data): string
    {
        return 'SSL · ' . $this->domain($data['domain_name'] ?? '') . (!empty($data['wildcard']) ? ' + wildcard' : '');
    }

    public function create($order): OODBBean
    {
        $data = json_decode($order->config, true, 16, JSON_THROW_ON_ERROR);
        $domain = $this->domain($data['domain_name'] ?? '');
        $dns = $this->zone((int)$order->client_id, $domain);
        $model = $this->di['db']->dispense('service_ssl');
        $model->client_id = (int)$order->client_id;
        $model->dns_id = $dns;
        $model->domain_name = $domain;
        $model->wildcard = (int)!empty($data['wildcard']);
        $model->phase = 'idle';
        $model->created_at = $model->updated_at = date('Y-m-d H:i:s');
        $this->di['db']->store($model);
        return $model;
    }

    public function activate($order, $model): bool
    {
        if (!$model || (int)$model->client_id !== (int)$order->client_id ||
            $this->zone((int)$order->client_id, $model->domain_name) !== (int)$model->dns_id) {
            throw new Problem('The original DNS Hosting service must be active.');
        }
        return true;
    }

    public function renew($order, $model): bool { return $this->activate($order, $model); }
    public function unsuspend($order, $model): bool { return $this->activate($order, $model); }
    public function uncancel($order, $model): bool { return $this->activate($order, $model); }
    public function suspend($order, $model): bool
    {
        if ($model) $this->query("UPDATE service_ssl SET csr=NULL,phase='idle',message=NULL WHERE id=?", [$model->id]);
        return true;
    }
    public function cancel($order, $model): bool { return $this->suspend($order, $model); }
    public function delete($order, $model): bool
    {
        if ($model && $model->id) $this->di['db']->trash($model);
        return true;
    }

    public function toApiArray(OODBBean $model, $deep=true, $identity=null): array
    {
        return [
            'id'=>(int)$model->id, 'domain_name'=>$model->domain_name, 'wildcard'=>(bool)$model->wildcard,
            'phase'=>$model->phase, 'message'=>$model->message, 'valid_until'=>(int)$model->valid_until,
            'staging'=>(bool)$model->staging, 'has_certificate'=>!empty($model->certificate),
        ];
    }

    private function owned(int $client, int $order): array
    {
        $row = $this->query("SELECT s.id,s.domain_name,s.dns_id,s.phase FROM service_ssl s
            JOIN client_order o ON o.service_id=s.id AND o.client_id=s.client_id
            WHERE o.id=? AND o.client_id=? AND o.service_type='ssl' AND o.status='active' AND (o.expires_at IS NULL OR o.expires_at>NOW())", [$order,$client])->fetch();
        if (!$row || $client < 1) throw new Problem('Active SSL order not found.');
        return $row;
    }

    public function enqueue(int $client, int $order, string $csr): bool
    {
        $row = $this->owned($client, $order);
        if ($this->zone($client, $row['domain_name']) !== (int)$row['dns_id']) {
            throw new Problem('Reactivate the original DNS Hosting service first.');
        }
        if (strlen($csr) > 16384 || !preg_match('~\A-----BEGIN CERTIFICATE REQUEST-----\s+([A-Za-z0-9+/=\r\n]+)\s+-----END CERTIFICATE REQUEST-----\z~D', trim($csr), $m)
            || base64_decode($m[1], true) === false || !@openssl_csr_get_public_key($csr)) {
            throw new Problem('Choose a PEM certificate request, up to 16 KiB. Never upload a private key.');
        }
        $db = $this->di['pdo'];
        $db->beginTransaction();
        try {
            $this->query('SELECT id FROM service_dns WHERE id=? FOR UPDATE', [$row['dns_id']])->fetchColumn();
            $now = time();
            $busy = $this->query("SELECT COUNT(*) FROM service_ssl WHERE dns_id=? AND
                (phase IN ('queued','working') OR requested>?)", [$row['dns_id'],$now-300])->fetchColumn();
            if ($busy) throw new Problem('A request is in progress or was submitted in the last five minutes.');
            $stmt = $this->query("UPDATE service_ssl SET phase='queued',requested=?,csr=?,message=NULL,updated_at=NOW()
                WHERE id=? AND client_id=? AND phase NOT IN ('queued','working')",
                [$now,trim($csr)."\n",$row['id'],$client]);
            if ($stmt->rowCount() !== 1) throw new Problem('Refresh the order and try again.');
            $db->commit();
        } catch (\Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            throw $e;
        }
        return true;
    }

    public function download(int $client, int $order, string $part): array
    {
        $row = $this->owned($client, $order);
        if (!in_array($part, ['certificate','chain','fullchain'], true)) throw new Problem('Invalid file.');
        $pem = $this->query("SELECT $part FROM service_ssl WHERE id=? AND client_id=?", [$row['id'],$client])->fetchColumn();
        if (!$pem) throw new Problem('Certificate file unavailable.');
        return ['filename'=>$row['domain_name'].'-'.$part.'.pem','pem'=>$pem];
    }
}
