<?php

declare(strict_types=1);

namespace {
    // Unit bootstrap intentionally has no WordPress. Keep these stubs guarded so
    // the same test can also be discovered in a WP-loaded test process.
    if (!class_exists('WP_Error')) {
        class WP_Error
        {
            public function __construct(
                private string $code = '',
                private string $message = '',
                private array $data = []
            ) {
            }

            public function get_error_code(): string
            {
                return $this->code;
            }

            public function get_error_data($key = ''): array
            {
                return $this->data;
            }
        }
    }

    if (!class_exists('WP_REST_Request')) {
        class WP_REST_Request
        {
        }
    }
}

namespace ClinicCore\Tests\Unit {
    use ClinicCore\Application\Finance\FinanceException;
    use ClinicCore\Rest\FinanceController;
    use PHPUnit\Framework\TestCase;
    use ReflectionClass;
    use ReflectionMethod;

    /** Request double; overrides only the source accessors used by refundBody(). */
    final class RefundRequestSourceDouble extends \WP_REST_Request
    {
        public function __construct(
            private array $json,
            private array $body,
            private array $query,
            private array $url = []
        ) {
        }

        public function get_json_params(): array
        {
            return $this->json;
        }

        public function get_body_params(): array
        {
            return $this->body;
        }

        public function get_query_params(): array
        {
            return $this->query;
        }

        public function get_url_params(): array
        {
            return $this->url;
        }
    }

    final class RefundRequestSourceTest extends TestCase
    {
        private function select(array $json, array $body, array $query, array $url = []): array
        {
            $controller = (new ReflectionClass(FinanceController::class))->newInstanceWithoutConstructor();
            $method = new ReflectionMethod(FinanceController::class, 'refundBody');
            $method->setAccessible(true);

            return $method->invoke(
                $controller,
                new RefundRequestSourceDouble($json, $body, $query, $url)
            );
        }

        public function testMixedJsonAndQueryFieldsAreRejected(): void
        {
            try {
                $this->select(['reason' => 'duplicate'], [], ['amount' => '100']);
                self::fail('Expected mixed request sources to be rejected');
            } catch (FinanceException $exception) {
                self::assertSame('CLINIC_VALIDATION_FAILED', $exception->errorCode);
                self::assertSame(422, $exception->httpStatus);
            }
        }

        public function testMixedFormAndJsonFieldsAreRejected(): void
        {
            $this->expectException(FinanceException::class);
            $this->expectExceptionMessage('مبلغ و دلیل بازپرداخت');
            $this->select(['amount' => '100'], ['reason' => 'duplicate'], []);
        }

        public function testSingleJsonSourceIsReturnedUnchanged(): void
        {
            $input = ['reason' => 'duplicate', 'amount' => '100'];

            self::assertSame($input, $this->select($input, [], []));
        }

        public function testSingleFormAndQuerySourcesRemainSupported(): void
        {
            $form = ['reason' => 'duplicate', 'amount' => '100'];
            $query = ['reason' => 'duplicate', 'amount' => '100'];

            self::assertSame($form, $this->select([], $form, []));
            self::assertSame($query, $this->select([], [], $query));
        }

        public function testUnrelatedJsonDoesNotMaskACompleteQueryPayload(): void
        {
            $query = ['reason' => 'duplicate', 'amount' => '100'];

            self::assertSame($query, $this->select(['unrelated' => 'value'], [], $query));
            self::assertSame([], $this->select(['unrelated' => 'value'], [], []));
        }
    }
}
