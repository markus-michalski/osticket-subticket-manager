<?php

declare(strict_types=1);

namespace SubticketManager\Tests\Smoke;

/**
 * "Create Subticket": osTicket's new ticket form links the ticket it creates
 *
 * @coversNothing
 */
final class SubticketFormSmokeTest extends SmokeTestCase
{
    /**
     * Open the form as the button does and send it
     *
     * @return int ID of the new ticket
     */
    private function createTicket(string $agent, ?int $parentId): int
    {
        $session = self::agent($agent);
        $form = $session->get('/scp/tickets.php?a=open' . ($parentId ? "&subticket_parent=$parentId" : ''));
        $this->assertStringContainsString('name="a" value="open"', $form->body);

        $fields = [
            '__CSRFToken__' => $form->csrfToken(),
            'do' => 'create',
            'a' => 'open',
            'uid' => self::value('SELECT id FROM ost_user ORDER BY id LIMIT 1'),
            'source' => 'Phone',
            'topicId' => self::value('SELECT topic_id FROM ost_help_topic ORDER BY topic_id LIMIT 1'),
            'deptId' => self::value("SELECT dept_id FROM ost_staff WHERE username = '$agent'"),
            'statusId' => 1,
            'signature' => 'none',
            'reply-to' => 'none',
            'subject' => 'Created with the form',
            'message' => 'Created with the form.',
        ];
        if (preg_match('/name="subticket_parent" value="(\d+)"/', $form->body, $match)) {
            $fields['subticket_parent'] = $match[1];
        }

        $before = (int)self::value('SELECT MAX(ticket_id) FROM ost_ticket');
        $response = $session->post('/scp/tickets.php', $fields);
        $after = (int)self::value('SELECT MAX(ticket_id) FROM ost_ticket');
        $this->assertSame($before + 1, $after, "Ticket not created, status $response->status");

        return $after;
    }

    public function testTheNewTicketIsLinkedToTheParent(): void
    {
        $parentId = self::ticket(self::number());

        $this->assertSame($parentId, self::parentOf($this->createTicket('linker', $parentId)));
    }

    public function testATicketFromThePlainFormHasNoParent(): void
    {
        // An abandoned form must not affect the next ticket
        self::agent('linker')->get('/scp/tickets.php?a=open&subticket_parent=' . self::ticket(self::number()));

        $this->assertNull(self::parentOf($this->createTicket('linker', null)));
    }

    public function testAForeignParentIsIgnored(): void
    {
        $foreignId = self::ticket(self::number());

        $this->assertNull(self::parentOf($this->createTicket('outsider', $foreignId)));
    }
}
