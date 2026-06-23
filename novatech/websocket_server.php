<?php
use Ratchet\MessageComponentInterface;
use Ratchet\ConnectionInterface;
require __DIR__ . '/vendor/autoload.php';
require __DIR__ . '/includes/db.php';

class Chat implements MessageComponentInterface {
    protected $clients;
    protected $groups;

    public function __construct() {
        $this->clients = new \SplObjectStorage;
        $this->groups = [];
    }

    public function onOpen(ConnectionInterface $conn) {
        $this->clients->attach($conn);
        echo "New connection! ({$conn->resourceId})\n";
    }

    public function onMessage(ConnectionInterface $from, $msg) {
        global $pdo;
        $data = json_decode($msg, true);

        if (isset($data['type']) && $data['type'] === 'join' && isset($data['study_group_id'])) {
            // Assign client to group on join
            $study_group_id = $data['study_group_id'];
            if (!isset($this->groups[$study_group_id])) {
                $this->groups[$study_group_id] = new \SplObjectStorage;
            }
            if (!$this->groups[$study_group_id]->contains($from)) {
                $this->groups[$study_group_id]->attach($from);
                $from->study_group_id = $study_group_id;
                echo "Client {$from->resourceId} joined group $study_group_id\n";
            }
        } elseif (isset($data['study_group_id'], $data['user_id'], $data['username'], $data['message'])) {
            $study_group_id = $data['study_group_id'];
            $user_id = $data['user_id'];
            $message = htmlspecialchars($data['message']);
            $username = htmlspecialchars($data['username']);

            try {
                // Store message in database
                $stmt = $pdo->prepare("
                    INSERT INTO messages (study_group_id, user_id, message, created_at)
                    VALUES (:study_group_id, :user_id, :message, NOW())
                ");
                $stmt->execute([
                    'study_group_id' => $study_group_id,
                    'user_id' => $user_id,
                    'message' => $message
                ]);
                echo "Message saved for group $study_group_id by user $user_id\n";

                // Update last_active timestamp
                $stmt = $pdo->prepare("UPDATE study_groups SET last_active = NOW() WHERE id = :study_group_id");
                $stmt->execute(['study_group_id' => $study_group_id]);
                echo "Updated last_active for group $study_group_id\n";

                // Fetch group name for notification
                $stmt = $pdo->prepare("SELECT name FROM study_groups WHERE id = :study_group_id");
                $stmt->execute(['study_group_id' => $study_group_id]);
                $group = $stmt->fetch(PDO::FETCH_ASSOC);
                if (!$group) {
                    echo "Group $study_group_id not found\n";
                    return;
                }

                // Fetch group members (enrolled students excluding sender)
                $stmt = $pdo->prepare("
                    SELECT e.user_id
                    FROM enrollments e
                    JOIN study_groups sg ON e.course_id = sg.course_id
                    WHERE sg.id = :study_group_id AND e.user_id != :user_id
                ");
                $stmt->execute(['study_group_id' => $study_group_id, 'user_id' => $user_id]);
                $members = $stmt->fetchAll(PDO::FETCH_ASSOC);

                // Insert notifications for group members
                $stmt = $pdo->prepare("
                    INSERT INTO notifications (user_id, type, message, created_at)
                    VALUES (:user_id, 'study_group', :message, NOW())
                ");
                foreach ($members as $member) {
                    $notification_message = "New message in {$group['name']}";
                    $stmt->execute([
                        'user_id' => $member['user_id'],
                        'message' => $notification_message
                    ]);
                }
                echo "Notifications sent for group $study_group_id: " . json_encode($members) . "\n";
            } catch (\PDOException $e) {
                echo "Database error: {$e->getMessage()}\n";
            }

            // Broadcast message to group
            $message_data = [
                'username' => $username,
                'message' => $message,
                'created_at' => date('Y-m-d H:i:s')
            ];
            if (isset($this->groups[$study_group_id])) {
                foreach ($this->groups[$study_group_id] as $client) {
                    $client->send(json_encode($message_data));
                }
            }
        }
    }

    public function onClose(ConnectionInterface $conn) {
        $this->clients->detach($conn);
        foreach ($this->groups as $study_group_id => $clients) {
            if ($clients->contains($conn)) {
                $clients->detach($conn);
                echo "Client {$conn->resourceId} left group $study_group_id\n";
            }
        }
        echo "Connection closed! ({$conn->resourceId})\n";
    }

    public function onError(ConnectionInterface $conn, \Exception $e) {
        echo "An error occurred: {$e->getMessage()}\n";
        $conn->close();
    }
}

$server = \Ratchet\Server\IoServer::factory(
    new \Ratchet\Http\HttpServer(
        new \Ratchet\WebSocket\WsServer(
            new Chat()
        )
    ),
    8080
);
$server->run();