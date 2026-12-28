<?php

namespace igorbunov\Checkbox;

use GuzzleHttp\Client;
use GuzzleHttp\Psr7\Request;
use igorbunov\Checkbox\Errors\BadRequestExceptionFactory;
use igorbunov\Checkbox\Errors\EmptyResponse;
use igorbunov\Checkbox\Errors\InvalidCredentials;
use igorbunov\Checkbox\Errors\Validation;
use igorbunov\Checkbox\Mappers\Cashier\CashierMapper;
use igorbunov\Checkbox\Mappers\CashRegisters\CashRegisterInfoMapper;
use igorbunov\Checkbox\Mappers\CashRegisters\CashRegisterMapper;
use igorbunov\Checkbox\Mappers\CashRegisters\CashRegistersMapper;
use igorbunov\Checkbox\Mappers\Receipts\AfterPaymentReceiptMapper;
use igorbunov\Checkbox\Mappers\Receipts\PrepaymentReceiptMapper;
use igorbunov\Checkbox\Mappers\Receipts\ReceiptMapper;
use igorbunov\Checkbox\Mappers\Receipts\ReceiptsMapper;
use igorbunov\Checkbox\Mappers\Receipts\ReturnPrePaymentReceiptsChainMapper;
use igorbunov\Checkbox\Mappers\Receipts\SellReceiptMapper;
use igorbunov\Checkbox\Mappers\Receipts\ServiceReceiptMapper;
use igorbunov\Checkbox\Mappers\Receipts\Taxes\GoodTaxesMapper;
use igorbunov\Checkbox\Mappers\Reports\ReportsMapper;
use igorbunov\Checkbox\Mappers\Shifts\CloseShiftMapper;
use igorbunov\Checkbox\Mappers\Shifts\CreateShiftMapper;
use igorbunov\Checkbox\Mappers\Shifts\ShiftMapper;
use igorbunov\Checkbox\Mappers\Shifts\ShiftsMapper;
use igorbunov\Checkbox\Mappers\Shifts\ZReportMapper;
use igorbunov\Checkbox\Mappers\Transactions\TransactionMapper;
use igorbunov\Checkbox\Mappers\Transactions\TransactionsMapper;
use igorbunov\Checkbox\Models\Cashier\Cashier;
use igorbunov\Checkbox\Models\CashRegisters\CashRegister;
use igorbunov\Checkbox\Models\CashRegisters\CashRegisterInfo;
use igorbunov\Checkbox\Models\CashRegisters\CashRegisters;
use igorbunov\Checkbox\Models\CashRegisters\CashRegistersQueryParams;
use igorbunov\Checkbox\Models\Receipts\AfterPaymentReceipt;
use igorbunov\Checkbox\Models\Receipts\PrepaymentReceipt;
use igorbunov\Checkbox\Models\Receipts\Receipt;
use igorbunov\Checkbox\Models\Receipts\Receipts;
use igorbunov\Checkbox\Models\Receipts\ReceiptsQueryParams;
use igorbunov\Checkbox\Models\Receipts\ReturnPrePaymentReceiptsChain;
use igorbunov\Checkbox\Models\Receipts\SellReceipt;
use igorbunov\Checkbox\Models\Receipts\ServiceReceipt;
use igorbunov\Checkbox\Models\Receipts\Taxes\GoodTaxes;
use igorbunov\Checkbox\Models\Reports\PeriodicalReportQueryParams;
use igorbunov\Checkbox\Models\Reports\Reports;
use igorbunov\Checkbox\Models\Reports\ReportsQueryParams;
use igorbunov\Checkbox\Models\Shifts\CloseShift;
use igorbunov\Checkbox\Models\Shifts\CreateShift;
use igorbunov\Checkbox\Models\Shifts\Shift;
use igorbunov\Checkbox\Models\Shifts\Shifts;
use igorbunov\Checkbox\Models\Shifts\ShiftsQueryParams;
use igorbunov\Checkbox\Models\Shifts\ZReport;
use igorbunov\Checkbox\Models\Transactions\Transaction;
use igorbunov\Checkbox\Models\Transactions\Transactions;
use igorbunov\Checkbox\Models\Transactions\TransactionsQueryParams;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\ResponseInterface;

class CheckboxJsonApi
{
    /** @var Routes $routes */
    private $routes;

    private ?Client $guzzleClient = null;

    private ?ClientInterface $httpClient = null;

    /** @var int $connectTimeout */
    private $connectTimeout;

    /** @var Config $config */
    private $config = null;

    /**
     * Request options.
     * @var array<string, mixed> $requestOptions
     */
    private $requestOptions;

    public const METHOD_GET = 'get';
    public const METHOD_POST = 'post';
    public const METHOD_PATCH = 'patch';

    /**
     * Constructor
     *
     * @param Config $config
     * @param int $connectTimeoutSeconds
     *
     */
    public function __construct(#[\SensitiveParameter] Config $config, int $connectTimeoutSeconds = 5)
    {
        $this->config = $config;
        $this->connectTimeout = $connectTimeoutSeconds;
        $this->routes = new Routes($this->config->get(Config::API_URL));

        $this->requestOptions = [
            'connect_timeout' => $this->connectTimeout,
            'headers' => [
                'Content-Type' => 'application/json',
                'X-License-Key' => $this->config->get(Config::LICENSE_KEY),
                'X-Client-Name' => $this->config->get(Config::HEADER_CLIENT_NAME),
                'X-Client-Version' => $this->config->get(Config::HEADER_CLIENT_VERSION),
            ]
        ];
    }

    /**
     * Use a caller-configured PSR-18 client for all API requests.
     *
     * Configure transport options such as timeouts on the client itself.
     *
     * @see https://www.php-fig.org/psr/psr-18/#clientinterface
     */
    public static function withHttpClient(
        #[\SensitiveParameter] Config $config,
        ClientInterface $httpClient
    ): self {
        $api = new self($config);
        $api->httpClient = $httpClient;

        return $api;
    }

    private function setHeadersWithToken(string $token): void
    {
        $this->requestOptions['headers']['Authorization'] = 'Bearer ' . $token;
    }

    /**
     * @param mixed $json
     * @param int $statusCode
     * @return void
     */
    private function validateResponseStatus($json, int $statusCode): void
    {
        switch ($statusCode) {
            case 400:
                $message = $json['message'] ?? '';

                throw BadRequestExceptionFactory::getExceptionByMessage($message);
            case 401:
            case 403:
                throw new InvalidCredentials($json['message']);
            case 422:
                throw new Validation($json);
        }

        if (!empty($json['message'])) {
            throw new \Exception($json['message']);
        }
    }

    // start Cashier methods //

    public function signInCashier(): void
    {
        $options = $this->requestOptions;
        $options['body'] = \json_encode([
            'login' => $this->config->get(Config::LOGIN),
            'password' => $this->config->get(Config::PASSWORD)
        ]);

        $response = $this->sendRequest(
            self::METHOD_POST,
            $this->routes->signInCashier(),
            $options
        );

        $jsonResponse = json_decode($response->getBody()->getContents(), true);

        if (is_null($jsonResponse)) {
            throw new EmptyResponse('Запрос вернул пустой результат');
        }

        $this->validateResponseStatus($jsonResponse, $response->getStatusCode());

        $this->setHeadersWithToken($jsonResponse['access_token']);
    }

    public function signOutCashier(): void
    {
        $response = $this->sendRequest(
            self::METHOD_POST,
            $this->routes->signOutCashier(),
            $this->requestOptions
        );

        $jsonResponse = json_decode($response->getBody()->getContents(), true);

        $this->validateResponseStatus($jsonResponse, $response->getStatusCode());
    }

    /*
    public function signInCashierViaSignature(string $signature)
    {
        $options = $this->requestOptions;
        $options['body'] = \json_encode([
            'signature' => $signature
        ]);

        $response = $this->sendRequest(
            self::METHOD_POST,
            $this->routes->signInCashierViaSignature(),
            $options
        );

        $jsonResponse = json_decode($response->getBody()->getContents(), true);

        $this->validateResponseStatus($jsonResponse, $response->getStatusCode());

        return $jsonResponse;
    }
    */


    public function signInCashierViaPinCode(): void
    {
        $options = $this->requestOptions;
        $options['body'] = \json_encode([
            'pin_code' => $this->config->get(Config::PINCODE)
        ]);

        $response = $this->sendRequest(
            self::METHOD_POST,
            $this->routes->signInCashierViaPinCode(),
            $options
        );

        $jsonResponse = json_decode($response->getBody()->getContents(), true);

        if (is_null($jsonResponse)) {
            throw new EmptyResponse('Запрос вернул пустой результат');
        }

        $this->validateResponseStatus($jsonResponse, $response->getStatusCode());

        $this->setHeadersWithToken($jsonResponse['access_token']);
    }


    public function getCashierProfile(): ?Cashier
    {
        $response = $this->sendRequest(
            self::METHOD_GET,
            $this->routes->getCashierProfile(),
            $this->requestOptions
        );

        $jsonResponse = json_decode($response->getBody()->getContents(), true);

        $this->validateResponseStatus($jsonResponse, $response->getStatusCode());

        return (new CashierMapper())->jsonToObject($jsonResponse);
    }

    public function getCashierShift(): ?Shift
    {
        $response = $this->sendRequest(
            self::METHOD_GET,
            $this->routes->getCashierShift(),
            $this->requestOptions
        );

        $jsonResponse = json_decode($response->getBody()->getContents(), true);

        $this->validateResponseStatus($jsonResponse, $response->getStatusCode());

        return (new ShiftMapper())->jsonToObject($jsonResponse);
    }

    /**
     * @return mixed
     */
    public function pingTaxServiceAction()
    {
        $response = $this->sendRequest(
            self::METHOD_POST,
            $this->routes->pingTaxServiceAction(),
            $this->requestOptions
        );

        $jsonResponse = json_decode($response->getBody()->getContents(), true);

        $this->validateResponseStatus($jsonResponse, $response->getStatusCode());

        return $jsonResponse;
    }

    // end Cashier methods //

    // start Shift methods //

    public function getShifts(ShiftsQueryParams $queryParams = null): ?Shifts
    {
        if (is_null($queryParams)) {
            $queryParams = new ShiftsQueryParams();
        }

        $response = $this->sendRequest(
            self::METHOD_GET,
            $this->routes->getShifts($queryParams),
            $this->requestOptions
        );

        $jsonResponse = json_decode($response->getBody()->getContents(), true);

        $this->validateResponseStatus($jsonResponse, $response->getStatusCode());

        return (new ShiftsMapper())->jsonToObject($jsonResponse);
    }

    public function createShift(): ?CreateShift
    {
        $response = $this->sendRequest(
            self::METHOD_POST,
            $this->routes->createShift(),
            $this->requestOptions
        );

        $jsonResponse = json_decode($response->getBody()->getContents(), true);

        $this->validateResponseStatus($jsonResponse, $response->getStatusCode());

        return (new CreateShiftMapper())->jsonToObject($jsonResponse);
    }

    public function getShift(string $shiftId): ?Shift
    {
        $response = $this->sendRequest(
            self::METHOD_GET,
            $this->routes->getShift($shiftId),
            $this->requestOptions
        );

        $jsonResponse = json_decode($response->getBody()->getContents(), true);

        $this->validateResponseStatus($jsonResponse, $response->getStatusCode());

        return (new ShiftMapper())->jsonToObject($jsonResponse);
    }

    public function closeShift(): ?CloseShift
    {
        $response = $this->sendRequest(
            self::METHOD_POST,
            $this->routes->closeShift(),
            $this->requestOptions
        );

        $jsonResponse = json_decode($response->getBody()->getContents(), true);

        $this->validateResponseStatus($jsonResponse, $response->getStatusCode());

        return (new CloseShiftMapper())->jsonToObject($jsonResponse);
    }

    // end Shift methods //

    // start cash registers methods //

    public function getCashRegisters(CashRegistersQueryParams $queryParams = null): ?CashRegisters
    {
        if (is_null($queryParams)) {
            $queryParams = new CashRegistersQueryParams();
        }

        $response = $this->sendRequest(
            self::METHOD_GET,
            $this->routes->getCashRegisters($queryParams),
            $this->requestOptions
        );

        $jsonResponse = json_decode($response->getBody()->getContents(), true);

        $this->validateResponseStatus($jsonResponse, $response->getStatusCode());

        return (new CashRegistersMapper())->jsonToObject($jsonResponse);
    }

    public function getCashRegister(string $registerId): ?CashRegister
    {
        $response = $this->sendRequest(
            self::METHOD_GET,
            $this->routes->getCashRegister($registerId),
            $this->requestOptions
        );

        $jsonResponse = json_decode($response->getBody()->getContents(), true);

        $this->validateResponseStatus($jsonResponse, $response->getStatusCode());

        return (new CashRegisterMapper())->jsonToObject($jsonResponse);
    }

    public function getCashRegisterInfo(): ?CashRegisterInfo
    {
        $response = $this->sendRequest(
            self::METHOD_GET,
            $this->routes->getCashRegisterInfo(),
            $this->requestOptions
        );

        $jsonResponse = json_decode($response->getBody()->getContents(), true);

        $this->validateResponseStatus($jsonResponse, $response->getStatusCode());

        return (new CashRegisterInfoMapper())->jsonToObject($jsonResponse);
    }

    // end cash registers methods //

    // start receipts methods //

    public function getReceipts(ReceiptsQueryParams $queryParams = null): ?Receipts
    {
        if (is_null($queryParams)) {
            $queryParams = new ReceiptsQueryParams();
        }
        $this->routes->getReceipts($queryParams);

        $response = $this->sendRequest(
            self::METHOD_GET,
            $this->routes->getReceipts($queryParams),
            $this->requestOptions
        );

        $jsonResponse = json_decode($response->getBody()->getContents(), true);

        $this->validateResponseStatus($jsonResponse, $response->getStatusCode());

        return (new ReceiptsMapper())->jsonToObject($jsonResponse);
    }

    public function getReceipt(string $receiptId): ?Receipt
    {
        $response = $this->sendRequest(
            self::METHOD_GET,
            $this->routes->getReceipt($receiptId),
            $this->requestOptions
        );

        $jsonResponse = json_decode($response->getBody()->getContents(), true);

        $this->validateResponseStatus($jsonResponse, $response->getStatusCode());

        return (new ReceiptMapper())->jsonToObject($jsonResponse);
    }

    public function createSellReceipt(SellReceipt $receipt): ?Receipt
    {
        $options = $this->requestOptions;
        $options['body'] = \json_encode((new SellReceiptMapper())->objectToJson($receipt));

        $response = $this->sendRequest(
            self::METHOD_POST,
            $this->routes->createSellReceipt(),
            $options
        );

        $jsonResponse = json_decode($response->getBody()->getContents(), true);

        $this->validateResponseStatus($jsonResponse, $response->getStatusCode());

        return (new ReceiptMapper())->jsonToObject($jsonResponse);
    }

    public function createPrepaymentReceipt(PrepaymentReceipt $receipt): ?Receipt
    {
        $options = $this->requestOptions;
        $options['body'] = \json_encode((new PrepaymentReceiptMapper())->objectToJson($receipt));

        $response = $this->sendRequest(
            self::METHOD_POST,
            $this->routes->createPrepaymentReceipt(),
            $options
        );

        $jsonResponse = json_decode($response->getBody()->getContents(), true);

        $this->validateResponseStatus($jsonResponse, $response->getStatusCode());

        return (new ReceiptMapper())->jsonToObject($jsonResponse);
    }

    /**
     * @param string $relation_id
     * @param ReturnPrePaymentReceiptsChain $returnPrePaymentReceiptsChain
     * @return array<int, Receipt|null>
     */
    public function createReturnPrePaymentReceiptsChain(
        string $relation_id,
        ReturnPrePaymentReceiptsChain $returnPrePaymentReceiptsChain
    ): array {
        $options = $this->requestOptions;
        $options['body'] = \json_encode(
            (new ReturnPrePaymentReceiptsChainMapper())->objectToJson(
                $returnPrePaymentReceiptsChain
            )
        );

        $response = $this->sendRequest(
            self::METHOD_POST,
            $this->routes->createReturnPrePaymentReceiptsChain($relation_id),
            $options
        );

        $jsonResponse = json_decode($response->getBody()->getContents(), true);

        $this->validateResponseStatus($jsonResponse, $response->getStatusCode());

        $receipts = [];
        foreach ($jsonResponse as $returnedReceipt) {
            $receipts[] = (new ReceiptMapper())->jsonToObject($returnedReceipt);
        }

        return $receipts;
    }

    public function createAfterPaymentReceipt(string $relationId, AfterPaymentReceipt $receipt): ?Receipt
    {
        $options = $this->requestOptions;
        $options['body'] = \json_encode((new AfterPaymentReceiptMapper())->objectToJson($receipt));

        $response = $this->sendRequest(
            self::METHOD_POST,
            $this->routes->createAfterPaymentReceipt($relationId),
            $options
        );

        $jsonResponse = json_decode($response->getBody()->getContents(), true);

        $this->validateResponseStatus($jsonResponse, $response->getStatusCode());

        return (new ReceiptMapper())->jsonToObject($jsonResponse);
    }

    public function createServiceReceipt(ServiceReceipt $receipt): ?Receipt
    {
        $options = $this->requestOptions;
        $options['body'] = \json_encode((new ServiceReceiptMapper())->objectToJson($receipt));

        $response = $this->sendRequest(
            self::METHOD_POST,
            $this->routes->createServiceReceipt(),
            $options
        );

        $jsonResponse = json_decode($response->getBody()->getContents(), true);

        $this->validateResponseStatus($jsonResponse, $response->getStatusCode());

        return (new ReceiptMapper())->jsonToObject($jsonResponse);
    }

    public function getReceiptPdf(string $receiptId): string
    {
        $response = $this->sendRequest(
            self::METHOD_GET,
            $this->routes->getReceiptPdf($receiptId),
            $this->requestOptions
        );

        $responseContents = $response->getBody()->getContents();

        $jsonResponse = json_decode($responseContents, true);

        $this->validateResponseStatus($jsonResponse, $response->getStatusCode());

        return $responseContents;
    }

    public function getReceiptHtml(string $receiptId): string
    {
        $response = $this->sendRequest(
            self::METHOD_GET,
            $this->routes->getReceiptHtml($receiptId),
            $this->requestOptions
        );

        $responseContents = $response->getBody()->getContents();

        $jsonResponse = json_decode($responseContents, true);

        $this->validateResponseStatus($jsonResponse, $response->getStatusCode());

        return $responseContents;
    }

    public function getReceiptText(string $receiptId): string
    {
        $response = $this->sendRequest(
            self::METHOD_GET,
            $this->routes->getReceiptText($receiptId),
            $this->requestOptions
        );

        $responseContents = $response->getBody()->getContents();

        $jsonResponse = json_decode($responseContents, true);

        $this->validateResponseStatus($jsonResponse, $response->getStatusCode());

        return $responseContents;
    }

    public function getReceiptQrCodeImage(string $receiptId): string
    {
        $options = $this->requestOptions;
        $options['headers']['Content-Type'] = 'image/png';

        $response = $this->sendRequest(
            self::METHOD_GET,
            $this->routes->getReceiptQrCodeImage($receiptId),
            $options
        );

        $responseContents = $response->getBody()->getContents();

        $jsonResponse = json_decode($responseContents, true);

        $this->validateResponseStatus($jsonResponse, $response->getStatusCode());

        return $responseContents;
    }

    public function getReceiptImagePng(string $receiptId, int $width = 30, int $paperWidth = 58): string
    {
        $options = $this->requestOptions;
        $options['headers']['Content-Type'] = 'image/png';

        $response = $this->sendRequest(
            self::METHOD_GET,
            $this->routes->getReceiptImagePng($receiptId, $width, $paperWidth),
            $options
        );

        $responseContents = $response->getBody()->getContents();

        $jsonResponse = json_decode($responseContents, true);

        $this->validateResponseStatus($jsonResponse, $response->getStatusCode());

        return $responseContents;
    }

    public function getReceiptImagePngLink(string $receiptId, int $width = 30, int $paperWidth = 58): string
    {
        return $this->routes->getReceiptImagePng($receiptId, $width, $paperWidth);
    }

    // end receipts methods //

    // start taxes methods //

    public function getAllTaxes(): ?GoodTaxes
    {
        $response = $this->sendRequest(
            self::METHOD_GET,
            $this->routes->getAllTaxes(),
            $this->requestOptions
        );

        $jsonResponse = json_decode($response->getBody()->getContents(), true);

        $this->validateResponseStatus($jsonResponse, $response->getStatusCode());

        return (new GoodTaxesMapper())->jsonToObject($jsonResponse);
    }

    // end taxes methods //

    // start report methods //

    public function createXReport(): ?ZReport
    {
        $response = $this->sendRequest(
            self::METHOD_POST,
            $this->routes->createXReport(),
            $this->requestOptions
        );

        $jsonResponse = json_decode($response->getBody()->getContents(), true);

        $this->validateResponseStatus($jsonResponse, $response->getStatusCode());

        return (new ZReportMapper())->jsonToObject($jsonResponse);
    }

    public function getReport(string $reportId): ?ZReport
    {
        $response = $this->sendRequest(
            self::METHOD_GET,
            $this->routes->getReport($reportId),
            $this->requestOptions
        );

        $jsonResponse = json_decode($response->getBody()->getContents(), true);

        $this->validateResponseStatus($jsonResponse, $response->getStatusCode());

        return (new ZReportMapper())->jsonToObject($jsonResponse);
    }

    public function getReportText(string $reportId, int $printArea = 42): string
    {
        if ($printArea < 10 or $printArea > 250) {
            throw new \Exception('That print area is not valid');
        }

        $response = $this->sendRequest(
            self::METHOD_GET,
            $this->routes->getReportText($reportId, $printArea),
            $this->requestOptions
        );

        $responseContents = $response->getBody()->getContents();

        $jsonResponse = json_decode($responseContents, true);

        $this->validateResponseStatus($jsonResponse, $response->getStatusCode());

        return $responseContents;
    }

    public function getPeriodicalReport(PeriodicalReportQueryParams $queryParams): string
    {
        $response = $this->sendRequest(
            self::METHOD_GET,
            $this->routes->getPeriodicalReport($queryParams),
            $this->requestOptions
        );

        $responseContents = $response->getBody()->getContents();

        $jsonResponse = json_decode($responseContents, true);

        $this->validateResponseStatus($jsonResponse, $response->getStatusCode());

        return $responseContents;
    }

    public function getReports(ReportsQueryParams $queryParams): ?Reports
    {
        $response = $this->sendRequest(
            self::METHOD_GET,
            $this->routes->getReports($queryParams),
            $this->requestOptions
        );

        $jsonResponse = json_decode($response->getBody()->getContents(), true);

        $this->validateResponseStatus($jsonResponse, $response->getStatusCode());

        return (new ReportsMapper())->jsonToObject($jsonResponse);
    }


    // end report methods //

    // start transaction methods //

    public function getTransaction(string $transactionId): ?Transaction
    {
        $response = $this->sendRequest(
            self::METHOD_GET,
            $this->routes->getTransaction($transactionId),
            $this->requestOptions
        );

        $jsonResponse = json_decode($response->getBody()->getContents(), true);

        $this->validateResponseStatus($jsonResponse, $response->getStatusCode());

        return (new TransactionMapper())->jsonToObject($jsonResponse);
    }

    public function getTransactions(TransactionsQueryParams $queryParams): ?Transactions
    {
        $response = $this->sendRequest(
            self::METHOD_GET,
            $this->routes->getTransactions($queryParams),
            $this->requestOptions
        );

        $jsonResponse = json_decode($response->getBody()->getContents(), true);

        $this->validateResponseStatus($jsonResponse, $response->getStatusCode());

        return (new TransactionsMapper())->jsonToObject($jsonResponse);
    }


    public function updateTransaction(string $transactionId, string $requestSignature): ?Transaction
    {
        $options = $this->requestOptions;
        $options['body'] = \json_encode([
            'request_signature' => $requestSignature
        ]);

        $response = $this->sendRequest(
            self::METHOD_PATCH,
            $this->routes->updateTransaction($transactionId),
            $options
        );

        $jsonResponse = json_decode($response->getBody()->getContents(), true);

        $this->validateResponseStatus($jsonResponse, $response->getStatusCode());

        return (new TransactionMapper())->jsonToObject($jsonResponse);
    }

    // end transaction methods //

    /**
     * @param array<mixed> $options
     */
    protected function sendRequest(
        string $method,
        string $uri = '',
        #[\SensitiveParameter] array $options = []
    ): ResponseInterface {
        if ($this->httpClient !== null) {
            $request = new Request(
                strtoupper($method),
                $uri,
                $options['headers'] ?? [],
                $options['body'] ?? null
            );

            return $this->httpClient->sendRequest($request);
        }

        $this->guzzleClient ??= new Client([
            'verify' => false,
            'http_errors' => false,
        ]);

        return $this->guzzleClient->request($method, $uri, $options);
    }
}
