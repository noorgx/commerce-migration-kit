<?php

declare(strict_types=1);

namespace B2BSubs\Tests\Integration;

final class RestApiTest extends StoreTestCase
{
    private function call(string $method, string $route): \WP_REST_Response
    {
        $res = rest_do_request(new \WP_REST_Request($method, '/b2bs/v1' . $route));
        return rest_get_server()->response_to_data($res, false) !== null ? $res : $res;
    }

    private function subscriptionFor(\WP_User $user): int
    {
        $this->paidOrder($user, $this->product('18.50', [], 'month'), 1);
        return (int) b2bs_container()->repo()->forUser($user->ID)[0]->id;
    }

    public function testCustomerPausesResumesCancels(): void
    {
        $user = $this->user('customer');
        $id = $this->subscriptionFor($user);
        wp_set_current_user($user->ID);
        self::assertSame('paused', $this->call('POST', "/subscriptions/{$id}/pause")->get_data()['status']);
        self::assertSame('paused', $this->call('POST', "/subscriptions/{$id}/pause")->get_data()['status'], 'repeat is not an error');
        self::assertSame('active', $this->call('POST', "/subscriptions/{$id}/resume")->get_data()['status']);
        self::assertSame('cancelled', $this->call('POST', "/subscriptions/{$id}/cancel")->get_data()['status']);
        $res = $this->call('POST', "/subscriptions/{$id}/resume");
        self::assertSame(409, $res->get_status(), 'cancelled is final');
    }

    public function testOtherCustomersSubscriptionIsNotFound(): void
    {
        $id = $this->subscriptionFor($this->user('customer'));
        wp_set_current_user($this->user('b2b_customer')->ID);
        self::assertSame(404, $this->call('GET', "/subscriptions/{$id}")->get_status());
        self::assertSame(404, $this->call('POST', "/subscriptions/{$id}/cancel")->get_status());
    }

    public function testAnonymousIsRejected(): void
    {
        self::assertSame(401, $this->call('GET', '/subscriptions')->get_status());
    }
}
