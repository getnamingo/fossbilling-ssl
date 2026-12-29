<?php
declare(strict_types=1);

namespace Box\Mod\Servicessl\Api;

use FOSSBilling\InformationException as Problem;

final class Client extends \FOSSBilling\Api\AbstractApi
{
    private function customer(): int
    {
        $who = $this->getIdentity();
        if (!$who instanceof \Model_Client && !$who instanceof \Box\Mod\Client\Entity\Client) {
            throw new Problem('Please sign in as a customer.');
        }
        return (int)(method_exists($who, 'getId') ? $who->getId() : $who->id);
    }

    private function requirePost(): void
    {
        $r = $this->di['request'];
        $expected = $this->di['session']->get('csrf_token');
        $provided = $r->headers->get('X-CSRF-TOKEN') ?? $r->request->get('CSRFToken');
        if (!$r->isMethod('POST') || !is_string($expected) || $expected === '' ||
            !is_string($provided) || !hash_equals($expected, $provided) ||
            (int)$this->di['session']->get('client_id') !== $this->customer()) {
            throw new Problem('Please refresh the page and sign in again.');
        }
    }

    public function zones($data = []): array
    {
        return array_column($this->getService()->zones($this->customer()), 'domain_name');
    }

    public function issue($data): bool
    {
        $this->requirePost();
        $file = $this->di['request']->files->get('csr');
        if (!$file instanceof \Symfony\Component\HttpFoundation\File\UploadedFile || !$file->isValid()) {
            throw new Problem('Select a PEM certificate request.');
        }
        try {
            if ($file->getSize() > 16384) throw new Problem('The CSR exceeds 16 KiB.');
            return $this->getService()->enqueue($this->customer(), (int)($data['order_id'] ?? 0), $file->getContent());
        } catch (Problem $e) {
            throw $e;
        } catch (\Throwable) {
            throw new Problem('Unable to queue this request. Contact support.');
        } finally {
            if (is_uploaded_file($file->getPathname())) @unlink($file->getPathname());
        }
    }

    public function download($data): array
    {
        $this->requirePost();
        return $this->getService()->download($this->customer(), (int)($data['order_id'] ?? 0), (string)($data['part'] ?? ''));
    }
}
