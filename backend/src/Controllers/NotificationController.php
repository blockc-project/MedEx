<?php

declare(strict_types=1);

namespace MedEx\Controllers;

use MedEx\Http\Request;
use MedEx\Http\Response;
use MedEx\Support\Val;

/**
 * In-app notifications (the bell): mark all as read, and send a message to the Admins.
 */
final class NotificationController extends Controller
{
    private const TYPES = ['System', 'Delivery', 'Order', 'Alert', 'Feedback', 'Inventory', 'Prescription'];

    /** POST /api/notifications/read-all */
    public function readAll(Request $request): Response
    {
        $user = $this->requireUser($request);
        $this->db->execute('UPDATE notifications SET is_read = 1 WHERE user_id = ? AND is_read = 0', [$user->userId]);
        return $this->ok();
    }

    /** POST /api/notifications/notify-admins — limited to 15 per 5 minutes per user. */
    public function notifyAdmins(Request $request): Response
    {
        $user = $this->requireUser($request);
        $this->container->rateLimiter()->hit("notify-admins:{$user->userId}", 15, 5 * 60, 'Notification limit reached. Try again in {seconds}s.');
        $title = Val::str($request->input('title'));
        $message = Val::str($request->input('message'));
        if ($title === '' || $message === '') {
            $this->fail(400, 'Title and message are required.');
        }
        $type = in_array($request->input('notificationType'), self::TYPES, true) ? (string) $request->input('notificationType') : 'System';
        $this->notifier->toAdmins(mb_substr($title, 0, 140), mb_substr($message, 0, 600), $type);
        $this->realtime->sync('full');
        return $this->ok();
    }
}
