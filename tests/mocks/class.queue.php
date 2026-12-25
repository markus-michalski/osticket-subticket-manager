<?php
/**
 * Mock of osTicket's class.queue.php, as far as queue-decoration.php needs it
 */

abstract class QueueColumnAnnotation {
    abstract static function annotate($query, $name);
}
