<?php

namespace Tests\Traits;

use App\Services\DigIdService\Models\DigIdSession;
use App\Services\DigIdService\Objects\DigIdSessionData;
use Throwable;

trait MakesTestDigIdSessions
{
    /**
     * @return array
     */
    protected function makeTestTvsSamlConfig(): array
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $csr = openssl_csr_new(['commonName' => 'webshop.example.test'], $key);
        $certificate = openssl_csr_sign($csr, null, $key, 1);

        $this->assertTrue(openssl_pkey_export($key, $privateKey));
        $this->assertTrue(openssl_x509_export($certificate, $publicCert));

        return [
            'sp' => [
                'entityId' => 'https://webshop.example.test',
                'assertionConsumerService' => ['url' => 'https://webshop.example.test/tvs/resolve'],
                'privateKey' => $privateKey,
                'x509cert' => $publicCert,
            ],
            'idp' => [
                'entityId' => 'https://tvs.example.test',
                'singleSignOnService' => ['url' => 'https://tvs.example.test/login'],
                'x509cert' => $publicCert,
            ],
        ];
    }

    /**
     * @param DigIdSessionData $data
     * @param string $bsn
     * @param string $completionCode
     * @throws Throwable
     * @return DigIdSession
     */
    protected function makeAuthorizedDigIdSession(
        DigIdSessionData $data,
        string $bsn,
        string $completionCode,
    ): DigIdSession {
        $session = DigIdSession::createSession($data);

        $session->update([
            'state' => DigIdSession::STATE_AUTHORIZED,
            'digid_uid' => $bsn,
            'meta' => [
                ...$session->meta,
                'completion_code_hash' => hash('sha256', $completionCode),
                'completion_consumed' => false,
            ],
        ]);

        return $session;
    }
}
