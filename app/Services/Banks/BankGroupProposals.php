<?php

declare(strict_types=1);

namespace App\Services\Banks;

use App\Enums\BankFilterAction;
use App\Models\BankFilter;
use App\Models\BankTransaction;
use App\Models\Expense;
use App\Models\Organization;
use App\Models\PlannedExpense;
use App\Models\PlannedIncome;
use App\Support\Banks\BankFilterDraft;
use App\Support\Banks\BankGroup;
use App\Support\Banks\BankMatch;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

/**
 * What the system proposes a filter does with a group, taken from what the family already has: a planned expense or
 * income that the movements pay, or a recorded expense they look like. It only looks: nothing is saved or linked.
 */
final class BankGroupProposals
{
    /** The days between a movement and a recorded expense of the same amount that make them look alike. */
    private const int DAYS = 7;

    /** The months back the recorded expenses are looked at. */
    private const int MONTHS = 12;

    /** The shortest name of an organization that counts as found in a text (a shorter one is in everything). */
    private const int MIN_NAME = 3;

    /**
     * The proposal for a group. A planned expense (or income) that is not finished, that no filter pays, and whose
     * organization is in the text of every movement or whose amount is the amount of every movement → pay its due
     * date. Otherwise the expenses of the last twelve months whose organization is in the text, or whose amount is
     * that of a movement within seven days of its date → create the expense like the latest of them (title without
     * the month, category, organization and person). Otherwise nothing. The draft has only the action and what it
     * needs; `BankFilterDraft::fromGroup()` adds the words.
     *
     * @param  BankGroup  $group  the group
     */
    public function for(BankGroup $group): ?BankFilterDraft
    {
        return $this->forAll(new Collection([$group]))[$group->key];
    }

    /**
     * The proposals for many groups, with what the family has read once for all of them (organizations, the planned
     * items a filter pays, the open planned items and the expenses of the last twelve months), so the queries do not
     * grow with the number of groups. The rule is the one of `for()`.
     *
     * @param  Collection<int, BankGroup>  $groups  the groups
     * @return array<string, BankFilterDraft|null> by the key of the group
     */
    public function forAll(Collection $groups): array
    {
        if ($groups->isEmpty()) {
            return [];
        }

        $context = $this->context();
        $proposals = [];

        foreach ($groups as $group) {
            $organizations = $this->organizationsIn($group, $context['organizations']);
            $proposals[$group->key] = $this->pay($group, $organizations, $context) ?? $this->create($group, $organizations, $context);
        }

        return $proposals;
    }

    /**
     * The proposals the signed-in person may act on: those of `forAll()`, a proposal to pay left out (as if the group
     * had none) for who cannot create a filter that pays. The page and the form of a new filter both ask here, so
     * they agree.
     *
     * @param  Collection<int, BankGroup>  $groups  the groups
     * @return array<string, BankFilterDraft|null> by the key of the group
     */
    public function visibleFor(Collection $groups): array
    {
        $mayPay = Gate::allows('create', [BankFilter::class, BankFilterAction::Pay]);

        return array_map(
            static fn (?BankFilterDraft $proposal): ?BankFilterDraft => $proposal?->action === BankFilterAction::Pay && ! $mayPay ? null : $proposal,
            $this->forAll($groups),
        );
    }

    /**
     * What the proposals of every group are made from, read once.
     *
     * @return array{organizations: Collection<int, Organization>, expense: list<PlannedExpense>, income: list<PlannedIncome>, expenses: Collection<int, Expense>, byCents: array<int, list<array{0: int, 1: int}>>}
     */
    private function context(): array
    {
        $taken = BankFilter::query()->get(['planned_expense_id', 'planned_income_id']);
        $takenExpenses = array_values(array_filter($taken->pluck('planned_expense_id')->all(), is_int(...)));
        $takenIncomes = array_values(array_filter($taken->pluck('planned_income_id')->all(), is_int(...)));
        $since = CarbonImmutable::today('Europe/Rome')->subMonths(self::MONTHS)->toDateString();

        /** @var Builder<PlannedExpense> $expenseQuery */
        $expenseQuery = PlannedExpense::query();
        /** @var Builder<PlannedIncome> $incomeQuery */
        $incomeQuery = PlannedIncome::query();
        /** @var list<PlannedExpense> $expense */
        $expense = $this->open($expenseQuery, $takenExpenses)->get()->all();
        /** @var list<PlannedIncome> $income */
        $income = $this->open($incomeQuery, $takenIncomes)->get()->all();

        $expenses = new Collection(Expense::query()->with(['category', 'organization'])->whereNotNull('date')->where('date', '>=', $since)->latest('date')->latest('id')->get()->all());
        // The expenses by amount, each as its place in the list (the latest first) and its day: a group looks up the
        // amounts of its movements instead of going through every expense of the year
        $byCents = [];

        foreach ($expenses->values() as $place => $recorded) {
            $byCents[Money::absCents($recorded->amount)][] = [$place, $this->dayNumber($recorded->date?->toDateString() ?? 'today')];
        }

        return [
            'organizations' => new Collection(Organization::query()->get()->all()),
            'expense' => $expense,
            'income' => $income,
            'expenses' => $expenses->values(),
            'byCents' => $byCents,
        ];
    }

    /**
     * The planned item to pay, when there is one.
     *
     * @param  BankGroup  $group  the group
     * @param  Collection<int, Organization>  $organizations  the organizations that are in the text of every movement
     * @param  array{expense: list<PlannedExpense>, income: list<PlannedIncome>}  $context  the open planned items
     */
    private function pay(BankGroup $group, Collection $organizations, array $context): ?BankFilterDraft
    {
        /** @var list<PlannedExpense|PlannedIncome> $candidates */
        $candidates = $context[$group->kind === 'expense' ? 'expense' : 'income'];

        $found = array_find($candidates, static fn (PlannedExpense|PlannedIncome $planned): bool => $organizations->contains('id', $planned->organization_id))
            ?? array_find($candidates, fn (PlannedExpense|PlannedIncome $planned): bool => is_numeric($planned->amount) && $this->everyAmountIs($group, $planned->amount));

        if ($found === null) {
            return null;
        }

        $title = trim((string) $found->title);

        return new BankFilterDraft(
            name: $group->name,
            direction: $group->kind,
            action: BankFilterAction::Pay,
            plannedExpenseId: $found instanceof PlannedExpense ? $found->id : null,
            plannedIncomeId: $found instanceof PlannedIncome ? $found->id : null,
            detail: $title !== '' ? $title : $found->organization?->name,
        );
    }

    /**
     * The planned items that can still be paid by a proposal: not finished, no filter pays them, oldest first (an old
     * rule left in `bank_match` does not count: only a filter pays).
     *
     * @param  Builder<PlannedExpense>|Builder<PlannedIncome>  $query  the planned items of the family
     * @param  list<int>  $taken  the ids of the ones a filter pays already
     * @return Builder<PlannedExpense>|Builder<PlannedIncome>
     */
    private function open(Builder $query, array $taken): Builder
    {
        return $query
            ->whereNotIn('id', $taken)
            ->where(static fn (Builder $query) => $query->whereNull('end_date')->orWhere('end_date', '>=', CarbonImmutable::today('Europe/Rome')->toDateString()))
            ->orderBy('id');
    }

    /**
     * The expense to create like a recorded one, when there is one. Only for money that went out: recorded expenses
     * are what the proposal is made from. The latest recorded expense of an organization in the text, or with the
     * amount of a movement and a date within seven days of it.
     *
     * @param  BankGroup  $group  the group
     * @param  Collection<int, Organization>  $organizations  the organizations that are in the text of every movement
     * @param  array{expenses: Collection<int, Expense>, byCents: array<int, list<array{0: int, 1: int}>>}  $context  the expenses of the last twelve months, the latest first, and by amount
     */
    private function create(BankGroup $group, Collection $organizations, array $context): ?BankFilterDraft
    {
        if ($group->kind !== 'expense') {
            return null;
        }

        $ids = $organizations->pluck('id')->all();
        $found = $ids === [] ? false : $context['expenses']->search(static fn (Expense $expense): bool => in_array($expense->organization_id, $ids, true));
        $place = is_int($found) ? $found : PHP_INT_MAX;

        foreach ($group->transactions as $row) {
            $booked = $row->booked_on ?? $row->value_on;

            if ($booked === null) {
                continue;
            }

            $day = $this->dayNumber($booked->toDateString());

            foreach ($context['byCents'][Money::absCents($row->amount)] ?? [] as [$candidate, $recordedDay]) {
                if ($candidate < $place && abs($recordedDay - $day) <= self::DAYS) {
                    $place = $candidate;
                }
            }
        }

        $like = $context['expenses']->get($place);

        if (! $like instanceof Expense) {
            return null;
        }

        [$title, $withMonth] = $this->withoutMonth($like->title);
        $detail = array_filter([$like->category?->name, $like->organization?->name], static fn (?string $part): bool => $part !== null && $part !== '');

        return new BankFilterDraft(
            name: $group->name,
            direction: $group->kind,
            action: BankFilterAction::Create,
            title: $title,
            titleWithMonth: $withMonth,
            categoryId: $like->category_id,
            organizationId: $like->organization_id,
            personId: $like->person_id,
            detail: $detail === [] ? null : implode(' · ', $detail),
        );
    }

    /**
     * The organizations of the family whose name is in the text (and the counterparty) of every movement of the group.
     *
     * @param  BankGroup  $group  the group
     * @param  Collection<int, Organization>  $all  the organizations of the family
     * @return Collection<int, Organization>
     */
    private function organizationsIn(BankGroup $group, Collection $all): Collection
    {
        $texts = $group->transactions->map(static fn (BankTransaction $row): string => BankMatch::normalize($row->text.' '.$row->counterparty));

        return $all->filter(static function (Organization $organization) use ($texts): bool {
            $name = BankMatch::normalize($organization->name);

            return mb_strlen($name) >= self::MIN_NAME && $texts->every(static fn (string $text): bool => str_contains($text, $name));
        })->values();
    }

    /**
     * Whether every movement of the group has this amount, in cents.
     *
     * @param  BankGroup  $group  the group
     * @param  numeric  $amount  the amount, with or without sign
     */
    private function everyAmountIs(BankGroup $group, mixed $amount): bool
    {
        $cents = Money::absCents($amount);

        return $group->transactions->every(fn (BankTransaction $row): bool => Money::absCents($row->amount) === $cents);
    }

    /**
     * A calendar day as a number of days, to compare two days without building dates.
     *
     * @param  string  $date  the day, `Y-m-d`
     */
    private function dayNumber(string $date): int
    {
        return intdiv((int) strtotime($date.' 00:00:00 UTC'), 86400);
    }

    /**
     * The title without the month and year at its end («Ricarica Satispay ottobre 2026» → «Ricarica Satispay»),
     * and whether there was one.
     *
     * @param  string  $title  the title of a recorded expense
     * @return array{0: string, 1: bool}
     */
    private function withoutMonth(string $title): array
    {
        $names = [];

        foreach (['it', 'en'] as $locale) {
            foreach (range(1, 12) as $month) {
                $date = CarbonImmutable::parse('2026-'.$month.'-01')->locale($locale);
                $names[] = preg_quote($date instanceof CarbonImmutable ? $date->translatedFormat('F') : '', '/');
            }
        }

        $stripped = trim((string) preg_replace('/\s+(?:'.implode('|', array_unique(array_filter($names))).')(?:\s+\d{4})?$/iu', '', $title));

        return $stripped === '' || $stripped === $title ? [$title, false] : [$stripped, true];
    }
}
