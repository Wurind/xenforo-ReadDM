<?php

namespace Wurind\ReadDM\Admin\Controller;

use XF\Admin\Controller\AbstractController;
use XF\Mvc\ParameterBag;

class ReadDM extends AbstractController
{
    protected function preDispatchController($action, ParameterBag $params)
    {
        $this->assertSuperAdmin();
    }

    protected function logAccess(string $action, int $conversationId = 0): void
    {
        \XF::db()->insert('xf_wurind_readdm_log', [
            'admin_user_id' => \XF::visitor()->user_id,
            'conversation_id' => $conversationId,
            'action' => $action,
            'log_date' => \XF::$time
        ]);
    }

    protected function getUserEntities(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        $users = [];

        if ($ids)
        {
            foreach (\XF::finder('XF:User')->where('user_id', $ids)->fetch() as $user)
            {
                $users[$user->user_id] = $user;
            }
        }

        return $users;
    }

    public function actionIndex()
    {
        $db = \XF::db();
        $search = trim($this->filter('search', 'str'));
        $users = trim($this->filter('users', 'str'));
        $page = max(1, $this->filter('page', 'uint'));
        $perPage = 10;

        $this->logAccess(($search !== '' || $users !== '') ? 'search' : 'list');

        $where = ['1 = 1'];
        $bind = [];

        if ($search !== '')
        {
            $where[] = '(LOCATE(?, c.title) > 0 OR EXISTS (
                SELECT 1 FROM xf_conversation_message AS m
                WHERE m.conversation_id = c.conversation_id
                AND LOCATE(?, m.message) > 0
            ))';

            $bind[] = $search;
            $bind[] = $search;
        }

        $usernames = array_unique(array_filter(
            array_map('trim', explode(',', $users)),
            static function ($value) { return $value !== ''; }
        ));

        foreach ($usernames as $username)
        {
            $where[] = '(c.username = ? OR EXISTS (
                SELECT 1 FROM xf_conversation_recipient AS r
                INNER JOIN xf_user AS u ON u.user_id = r.user_id
                WHERE r.conversation_id = c.conversation_id AND u.username = ?
            ) OR EXISTS (
                SELECT 1 FROM xf_conversation_message AS m
                WHERE m.conversation_id = c.conversation_id AND m.username = ?
            ))';

            $bind[] = $username;
            $bind[] = $username;
            $bind[] = $username;
        }

        $whereSql = implode(' AND ', $where);

        $total = (int) $db->fetchOne(
            "SELECT COUNT(*) FROM xf_conversation_master AS c WHERE $whereSql",
            $bind
        );

        $page = min($page, max(1, (int) ceil($total / $perPage)));
        $offset = ($page - 1) * $perPage;

        $conversations = $db->fetchAll(
            "SELECT c.conversation_id, c.title, c.user_id, c.username,
                c.start_date, c.reply_count, c.recipient_count,
                c.last_message_date, c.last_message_username, c.last_message_user_id
             FROM xf_conversation_master AS c WHERE $whereSql
             ORDER BY c.last_message_date DESC, c.conversation_id DESC
             LIMIT $perPage OFFSET $offset",
            $bind
        );

        $participantMap = [];

        $userIds = array_merge(
            array_column($conversations, 'user_id'),
            array_column($conversations, 'last_message_user_id')
        );

        if ($conversations)
        {
            $ids = array_map('intval', array_column($conversations, 'conversation_id'));
            $placeholders = implode(',', array_fill(0, count($ids), '?'));

            $participants = $db->fetchAll(
                "SELECT r.conversation_id, r.user_id, r.recipient_state,
                    COALESCE(u.username, CONCAT('#', r.user_id)) AS username
                 FROM xf_conversation_recipient AS r
                 LEFT JOIN xf_user AS u ON u.user_id = r.user_id
                 WHERE r.conversation_id IN ($placeholders)
                 ORDER BY u.username ASC",
                $ids
            );

            foreach ($participants as $participant)
            {
                $participantMap[$participant['conversation_id']][] = $participant;
                $userIds[] = $participant['user_id'];
            }
        }

        $userEntities = $this->getUserEntities($userIds);

        foreach ($conversations as &$conversation)
        {
            $conversation['participants'] = [];
            $conversation['user'] = $userEntities[$conversation['user_id']] ?? null;
            $conversation['last_user'] = $userEntities[$conversation['last_message_user_id']] ?? null;

            foreach ($participantMap[$conversation['conversation_id']] ?? [] as $member)
            {
                if ((int) $member['user_id'] === (int) $conversation['user_id'])
                {
                    continue;
                }

                $member['user'] = $userEntities[$member['user_id']] ?? null;
                $conversation['participants'][] = $member;
            }

            $conversation['message_count'] = (int) $conversation['reply_count'] + 1;
        }

        unset($conversation);

        return $this->view(
            'Wurind\ReadDM:Conversation\Listing',
            'wurind_readdm_list',
            [
                'conversations' => $conversations,
                'search' => $search,
                'users' => $users,
                'page' => $page,
                'perPage' => $perPage,
                'total' => $total
            ]
        );
    }

    public function actionView()
    {
        $db = \XF::db();

        $conversationId = $this->filter('conversation_id', 'uint');
        $search = trim($this->filter('search', 'str'));
        $users = trim($this->filter('users', 'str'));
        $listPage = max(1, $this->filter('list_page', 'uint'));
        $page = max(1, $this->filter('page', 'uint'));
        $perPage = 10;

        $conversation = $db->fetchRow(
            'SELECT * FROM xf_conversation_master WHERE conversation_id = ?',
            $conversationId
        );

        if (!$conversation)
        {
            return $this->notFound();
        }

        $this->logAccess('view', $conversationId);

        $total = (int) $db->fetchOne(
            'SELECT COUNT(*) FROM xf_conversation_message WHERE conversation_id = ?',
            $conversationId
        );

        $page = min($page, max(1, (int) ceil($total / $perPage)));
        $offset = ($page - 1) * $perPage;

        $messages = $db->fetchAll(
            "SELECT message_id, user_id, username, message, message_date, attach_count
             FROM xf_conversation_message WHERE conversation_id = ?
             ORDER BY message_date ASC, message_id ASC
             LIMIT $perPage OFFSET $offset",
            $conversationId
        );

        $participants = $db->fetchAll(
            "SELECT r.user_id, r.recipient_state,
                COALESCE(u.username, CONCAT('#', r.user_id)) AS username
             FROM xf_conversation_recipient AS r
             LEFT JOIN xf_user AS u ON u.user_id = r.user_id
             WHERE r.conversation_id = ? ORDER BY u.username ASC",
            $conversationId
        );

        $userEntities = $this->getUserEntities(array_merge(
            [$conversation['user_id'], $conversation['last_message_user_id']],
            array_column($messages, 'user_id'),
            array_column($participants, 'user_id')
        ));

        $conversation['user'] = $userEntities[$conversation['user_id']] ?? null;
        $conversation['last_user'] = $userEntities[$conversation['last_message_user_id']] ?? null;

        foreach ($messages as &$message)
        {
            $message['is_starter'] = (int) $message['user_id'] === (int) $conversation['user_id'];
            $message['user'] = $userEntities[$message['user_id']] ?? null;
        }

        unset($message);

        foreach ($participants as &$participant)
        {
            $participant['user'] = $userEntities[$participant['user_id']] ?? null;
        }

        unset($participant);

        return $this->view(
            'Wurind\ReadDM:Conversation\View',
            'wurind_readdm_view',
            [
                'conversation' => $conversation,
                'messages' => $messages,
                'participants' => $participants,
                'search' => $search,
                'users' => $users,
                'listPage' => $listPage,
                'page' => $page,
                'perPage' => $perPage,
                'total' => $total
            ]
        );
    }
}