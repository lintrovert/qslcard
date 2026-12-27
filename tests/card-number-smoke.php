<?php
declare(strict_types=1);
// New card IDs (card_numbers() in backend/lib/bootstrap.php): QSL-date-XXXX, four characters that are easy to read and
// type; never one that is taken, never the same twice in a batch, longer ones once a day is full. No database needed.
require dirname(__DIR__) . '/backend/lib/bootstrap.php';
function check(bool $ok, string $what): void { if (!$ok) { echo "FAIL $what\n"; exit(1); } }

/** Answers the one query with the IDs that $taken says exist. */
final class CardNumberDb extends PDO
{
    public int $queries = 0;
    public function __construct(private Closure $taken) {}
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $this->queries++;
        return new class($this->taken) extends PDOStatement {
            private array $rows = [];
            public function __construct(private Closure $taken) {}
            public function execute(?array $params = null): bool { $this->rows = array_values(array_filter($params ?? [], $this->taken)); return true; }
            public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array { return $this->rows; }
        };
    }
}
$short = '/^QSL-' . date('Ymd') . '-[2-9BCDFGHJKMNPQRSTVWXYZ]{4}$/D';

$db = new CardNumberDb(static fn(): bool => false);
check(preg_match($short, generate_record_no($db)) === 1, 'One ID: date and four plain characters');
$many = card_numbers($db, 2000);
check(count($many) === 2000 && count(array_unique($many)) === 2000 && count(preg_grep($short, $many)) === 2000, 'A full import: 2000 different ones');
check($db->queries < 10, 'Checked together, not one by one');
check(card_numbers($db, 0) === [], 'None asked, none made');

$first = []; $db = new CardNumberDb(static function (string $id) use (&$first): bool { if (count($first) < 3) { $first[] = $id; return true; } return false; });
check(!in_array(generate_record_no($db), $first, true) && count($first) === 3, 'A taken ID is not used');
$db = new CardNumberDb(static fn(string $id): bool => strlen($id) < 18);
check(preg_match('/-[2-9B-Z]{5}$/D', generate_record_no($db)) === 1, 'All four-character ones taken: five characters');
echo "PASS card IDs: format, no repeats, taken ones skipped, longer when a day is full\n";
