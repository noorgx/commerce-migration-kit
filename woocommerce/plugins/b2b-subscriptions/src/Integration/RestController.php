<?php

declare(strict_types=1);

namespace B2BSubs\Integration;

use B2BSubs\Domain\InvalidTransition;
use B2BSubs\Domain\Subscription;
use B2BSubs\Domain\SubscriptionStatus;
use B2BSubs\Infrastructure\SubscriptionRepository;

/**
 * REST API (namespace b2bs/v1). Customers see and change only their own subscriptions;
 * shop managers can see all. Errors use WP_Error with HTTP status codes.
 */
final class RestController
{
    private const NS = 'b2bs/v1';

    public function __construct(private readonly SubscriptionRepository $repo)
    {
    }

    public function register(): void
    {
        add_action('rest_api_init', function (): void {
            register_rest_route(self::NS, '/subscriptions', [
                'methods' => 'GET',
                'callback' => [$this, 'list'],
                'permission_callback' => static fn (): bool => is_user_logged_in(),
            ]);
            register_rest_route(self::NS, '/subscriptions/(?P<id>\d+)', [
                'methods' => 'GET',
                'callback' => [$this, 'get'],
                'permission_callback' => static fn (): bool => is_user_logged_in(),
                'args' => ['id' => ['validate_callback' => static fn ($v): bool => ctype_digit((string) $v)]],
            ]);
            register_rest_route(self::NS, '/subscriptions/(?P<id>\d+)/(?P<action>pause|resume|cancel)', [
                'methods' => 'POST',
                'callback' => [$this, 'change'],
                'permission_callback' => static fn (): bool => is_user_logged_in(),
            ]);
            register_rest_route(self::NS, '/renewals/run', [
                'methods' => 'POST',
                'callback' => static fn (): \WP_REST_Response => new \WP_REST_Response(b2bs_container()->renewals()->run()),
                'permission_callback' => static fn (): bool => current_user_can('manage_woocommerce'),
            ]);
        });
    }

    public function list(\WP_REST_Request $req): \WP_REST_Response
    {
        $userId = current_user_can('manage_woocommerce') && $req->get_param('user_id') ? (int) $req->get_param('user_id') : get_current_user_id();
        return new \WP_REST_Response(array_map($this->view(...), $this->repo->forUser($userId)));
    }

    public function get(\WP_REST_Request $req): \WP_REST_Response|\WP_Error
    {
        $sub = $this->owned((int) $req['id']);
        return $sub instanceof \WP_Error ? $sub : new \WP_REST_Response($this->view($sub) + ['renewals' => $this->repo->renewals((int) $sub->id)]);
    }

    public function change(\WP_REST_Request $req): \WP_REST_Response|\WP_Error
    {
        $sub = $this->owned((int) $req['id']);
        if ($sub instanceof \WP_Error) {
            return $sub;
        }
        $to = match ((string) $req['action']) {
            'pause' => SubscriptionStatus::Paused,
            'resume' => SubscriptionStatus::Active,
            default => SubscriptionStatus::Cancelled,
        };
        if ($sub->status === $to) {
            return new \WP_REST_Response($this->view($sub)); // idempotent: repeating a request is not an error
        }
        try {
            $next = $sub->transition($to);
        } catch (InvalidTransition $e) {
            return new \WP_Error('b2bs_invalid_transition', $e->getMessage(), ['status' => 409]);
        }
        $this->repo->save($next);
        return new \WP_REST_Response($this->view($next));
    }

    private function owned(int $id): Subscription|\WP_Error
    {
        $sub = $this->repo->find($id);
        if ($sub === null || ($sub->userId !== get_current_user_id() && !current_user_can('manage_woocommerce'))) {
            // Same answer for "missing" and "not yours": no probing of other customers' ids.
            return new \WP_Error('b2bs_not_found', __('Subscription not found.', 'b2b-subscriptions'), ['status' => 404]);
        }
        return $sub;
    }

    /** @return array<string, int|string> */
    private function view(Subscription $s): array
    {
        return [
            'id' => (int) $s->id,
            'product_id' => $s->productId,
            'quantity' => $s->quantity,
            'interval' => $s->interval->value,
            'status' => $s->status->value,
            'next_renewal' => $s->nextRenewal->format(DATE_ATOM),
            'parent_order_id' => $s->parentOrderId,
        ];
    }
}
