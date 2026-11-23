<?php

namespace Tests\Fakes;

/**
 * * أودو وهمي لقيود الحساب البنكي (account.bank.statement.line و account.move)
 * * فوق FakeOdooClientFactory ، عشان التستات تمر على خدمة أودو الحقيقية
 * * (LetterOfGuaranteeService) من غير شبكة
 *
 * * بيرد على النداءات اللي الخدمة بتعملها :
 * *   - إنشاء قيد : create على account.bank.statement.line ، وبعدين read للـ move_id
 * *   - مسح قيد  : read للحالة ، و button_draft ، و unlink على account.move
 * * أي قيد مااتمسحش بيعتبر موجود و posted ، حتى لو التست كتب رقمه بإيده
 *
 *   $odoo = FakeOdooJournalEntries::install($this->odoo());
 *   $odoo->failUnlinkFor = [700];
 *   ... exercise the app ...
 *   $this->assertSame(['create:800001', 'unlink:700'], $odoo->calls);
 */
class FakeOdooJournalEntries
{
    /** @var list<array{journal_entry_id: int, amount: float, date: string, ref: ?string}> */
    public array $created = [];

    /** @var list<int> */
    public array $unlinked = [];

    /** @var list<string> كل create و unlink بالترتيب ، زي 'create:800001' و 'unlink:700' */
    public array $calls = [];

    public bool $failOnCreate = false;

    public bool $failOnUnlink = false;

    /** @var list<int> مسح القيود دي بس هو اللي يفشل */
    public array $failUnlinkFor = [];

    /** @var array<int, int> statement line id → journal entry id */
    private array $lines = [];

    /** @var array<int, string> journal entry id → حالته لو اتغيرت */
    private array $states = [];

    private int $nextLineId = 700000;

    private int $nextJournalEntryId = 800000;

    public static function install(FakeOdooClientFactory $factory): self
    {
        $fake = new self;
        $factory->respond('authenticate', 7);
        $factory->respond('execute_kw', fn (array $args) => $fake->answer($args));

        return $fake;
    }

    /**
     * @param  array  $args  [db, uid, password, model, method, params, kwargs]
     */
    public function answer(array $args): mixed
    {
        $model = $args[3] ?? null;
        $method = $args[4] ?? null;
        $params = $args[5] ?? [];

        if ($model === 'account.bank.statement.line' && $method === 'create') {
            return $this->createLine($params[0] ?? []);
        }
        if ($model === 'account.bank.statement.line' && $method === 'read') {
            $lineId = (int) ($params[0][0] ?? 0);
            $journalEntryId = $this->lines[$lineId] ?? null;

            return $journalEntryId ? [['id' => $lineId, 'move_id' => [$journalEntryId, 'FAKE/'.$journalEntryId]]] : [];
        }
        if ($model === 'account.move') {
            return $this->answerJournalEntry((string) $method, (int) ($params[0][0] ?? 0));
        }

        return [];
    }

    /**
     * @return list<float>
     */
    public function createdAmounts(): array
    {
        return array_map(fn (array $entry) => $entry['amount'], $this->created);
    }

    public function lastCreatedJournalEntryId(): ?int
    {
        $last = end($this->created);

        return $last ? $last['journal_entry_id'] : null;
    }

    private function createLine(array $data): mixed
    {
        if ($this->failOnCreate) {
            return ['faultCode' => 1, 'faultString' => 'Fake Odoo create failure'];
        }

        $lineId = ++$this->nextLineId;
        $journalEntryId = ++$this->nextJournalEntryId;
        $this->lines[$lineId] = $journalEntryId;
        $this->calls[] = 'create:'.$journalEntryId;
        // الخدمة بتبعت المبلغ بالسالب (createLgIssuanceCashCover)
        $this->created[] = [
            'journal_entry_id' => $journalEntryId,
            'amount' => abs((float) ($data['amount'] ?? 0)),
            'date' => (string) ($data['date'] ?? ''),
            'ref' => $data['ref'] ?? null,
        ];

        return $lineId;
    }

    private function answerJournalEntry(string $method, int $journalEntryId): mixed
    {
        $exists = ! in_array($journalEntryId, $this->unlinked, true);

        return match ($method) {
            'read' => $exists ? [['id' => $journalEntryId, 'state' => $this->states[$journalEntryId] ?? 'posted']] : [],
            'button_draft' => $this->setState($journalEntryId, 'draft'),
            'action_post' => $this->setState($journalEntryId, 'posted'),
            'button_cancel' => $this->setState($journalEntryId, 'cancel'),
            'unlink' => $this->unlinkJournalEntry($journalEntryId),
            default => [],
        };
    }

    private function setState(int $journalEntryId, string $state): bool
    {
        $this->states[$journalEntryId] = $state;

        return true;
    }

    private function unlinkJournalEntry(int $journalEntryId): mixed
    {
        if ($this->failOnUnlink || in_array($journalEntryId, $this->failUnlinkFor, true)) {
            return ['faultCode' => 1, 'faultString' => 'Fake Odoo unlink failure'];
        }

        $this->calls[] = 'unlink:'.$journalEntryId;
        $this->unlinked[] = $journalEntryId;

        return true;
    }
}
