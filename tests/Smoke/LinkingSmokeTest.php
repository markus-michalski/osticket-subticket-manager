<?php

declare(strict_types=1);

namespace SubticketManager\Tests\Smoke;

/**
 * Linking and unlinking through the endpoint of the panel
 *
 * @coversNothing
 */
final class LinkingSmokeTest extends SmokeTestCase
{
    /**
     * @return array<string, array{string}>
     */
    public function ticketNumbers(): array
    {
        return [
            'leading zeros' => ['000123'],
            'letters and a dash' => ['SUP-77'],
            'plain number' => ['845213'],
        ];
    }

    /**
     * @dataProvider ticketNumbers
     */
    public function testAnAgentLinksAndUnlinksByTicketNumber(string $number): void
    {
        $parentId = self::ticket($number);
        $childNumber = self::number();
        $childId = self::ticket($childNumber);

        $result = self::link('linker', $childId, $number)->result();
        $this->assertTrue($result['success'], $result['message']);
        $this->assertSame($parentId, self::parentOf($childId));

        $page = self::agent('linker')->get("/scp/tickets.php?id=$childId")->body;
        $this->assertStringContainsString("<strong>#$number:</strong> Subject of $number", $page);
        $this->assertSame(1, substr_count($page, 'class="subticket-panel section-break"'));

        $children = self::agent('linker')->get("/scp/ajax-subticket.php?action=children&tid=$parentId")->result();
        $this->assertSame([$childNumber], array_column($children['data'], 'number'));

        $status = self::agent('linker')
            ->get("/scp/ajax-subticket.php?action=batch_parent_status&ticket_ids=$parentId,$childId")->result();
        $this->assertSame(['is_parent' => true, 'child_count' => 1], $status['data'][$parentId]);
        $this->assertSame(['is_parent' => false, 'child_count' => 0], $status['data'][$childId]);

        $result = self::agent('linker')->panelAction('unlink', ['child_id' => $childId])->result();
        $this->assertTrue($result['success'], $result['message']);
        $this->assertNull(self::parentOf($childId));
    }

    public function testLinkingNeedsAValidToken(): void
    {
        $number = self::number();
        self::ticket($number);
        $childId = self::ticket(self::number());

        $fields = ['child_id' => $childId, 'parent_id' => $number];
        foreach (['' => 'Missing CSRF token', 'wrong' => 'Invalid CSRF token'] as $token => $message) {
            $result = self::agent('linker')->panelAction('link', $fields + ['csrf_token' => $token])->result();
            $this->assertSame($message, $result['message']);
        }

        // osTicket itself refuses a request without its header
        $response = self::agent('linker')->post('/scp/ajax-subticket.php?action=link', $fields);
        $this->assertStringContainsString('Valid CSRF Token Required', $response->body);

        $this->assertNull(self::parentOf($childId));
    }

    public function testTheRoleNeedsThePermissionToLink(): void
    {
        $number = self::number();
        self::ticket($number);
        $childId = self::ticket(self::number());

        $this->assertSame(
            'You do not have access to this ticket',
            self::link('reader', $childId, $number)->result()['message']
        );
        $this->assertNull(self::parentOf($childId));

        // Reading is allowed
        $this->assertTrue(
            self::agent('reader')->get("/scp/ajax-subticket.php?action=children&tid=$childId")->result()['success']
        );
    }

    public function testTicketsOfOtherDepartmentsAreRefused(): void
    {
        [$own, $foreign] = [self::number(), self::number()];
        $ownId = self::ticket($own, 'other');
        $foreignId = self::ticket($foreign);

        // An unknown number gets the same answer as a foreign one
        foreach ([$foreign, 'UNKNOWN-1'] as $number) {
            $this->assertSame(
                'Parent ticket not found or not accessible',
                self::link('outsider', $ownId, $number)->result()['message']
            );
        }
        $this->assertFalse(self::link('outsider', $foreignId, $own)->result()['success']);
        $this->assertFalse(
            self::agent('outsider')->get("/scp/ajax-subticket.php?action=children&tid=$foreignId")->result()['success']
        );
        $this->assertNull(self::parentOf($ownId));
        $this->assertNull(self::parentOf($foreignId));
    }

    public function testMergedTicketsKeepTheirParent(): void
    {
        [$parent, $child, $other] = [self::number(), self::number(), self::number()];
        $parentId = self::ticket($parent);
        $childId = self::ticket($child);
        self::ticket($other);
        self::helpdesk('merge', $parent, $child);
        $this->assertSame($parentId, self::parentOf($childId));

        $result = self::agent('smokeadmin')->panelAction('unlink', ['child_id' => $childId])->result();
        $this->assertSame('Merged tickets cannot be unlinked', $result['message']);
        $this->assertSame(
            'Merged tickets cannot be linked',
            self::link('smokeadmin', $childId, $other)->result()['message']
        );
        $this->assertSame($parentId, self::parentOf($childId));
    }

    public function testLoopsAreRefused(): void
    {
        [$first, $second] = [self::number(), self::number()];
        $firstId = self::ticket($first);
        $secondId = self::ticket($second);
        $this->assertTrue(self::link('linker', $secondId, $first)->result()['success']);

        $this->assertSame('Failed to link tickets', self::link('linker', $firstId, $second)->result()['message']);
        $this->assertNull(self::parentOf($firstId));
    }

    public function testTheRequestLimitIsAnsweredWithStatus429(): void
    {
        // An own session, the limit counts per session
        $session = Session::forAgent('linker');

        // 100 requests per minute; on a slow machine the first ones expire meanwhile
        $allowed = 0;
        do {
            $response = $session->get('/scp/ajax-subticket.php?action=children&tid=abc');
        } while ($response->status === 200 && ++$allowed < 1000);

        $this->assertSame(429, $response->status);
        $this->assertGreaterThanOrEqual(100, $allowed);
        $this->assertStringContainsString('Too many requests', $response->result()['message']);
    }

    public function testVisitorsAndUnknownActionsAreRefused(): void
    {
        $this->assertStringNotContainsString(
            '"success"',
            (new Session())->get('/scp/ajax-subticket.php?action=children&tid=1')->body
        );
        $this->assertSame(400, self::agent('linker')->get('/scp/ajax-subticket.php?action=create')->status);
    }
}
