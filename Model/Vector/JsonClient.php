<?php
declare(strict_types=1);

namespace Genaker\PgSearch\Model\Vector;

use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\HTTP\Client\CurlFactory;

/**
 * Sends one JSON request to an AI service. Keys go in headers only, so they never get into a log with an address.
 */
class JsonClient
{
    public function __construct(private readonly CurlFactory $curlFactory)
    {
    }

    public function post(string $url, array $headers, array $body, int $timeout): array
    {
        $curl = $this->curlFactory->create();
        $curl->setTimeout($timeout);
        $curl->setHeaders($headers + ['Content-Type' => 'application/json']);
        $curl->post($url, (string)json_encode($body, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE));
        $answer = json_decode((string)$curl->getBody(), true);
        if ($curl->getStatus() !== 200 || !is_array($answer)) {
            throw new LocalizedException(__(
                'The AI service answered with status %1: %2',
                $curl->getStatus(),
                mb_substr((string)($answer['error']['message'] ?? 'no explanation'), 0, 300)
            ));
        }
        return $answer;
    }
}
