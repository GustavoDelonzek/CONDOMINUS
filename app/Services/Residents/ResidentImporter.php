<?php

namespace App\Services\Residents;

use App\Enums\MembershipRelationship;
use App\Http\Enums\EnumRoleUser;
use App\Http\Services\ResidentService;
use App\Models\Condominium;
use App\Models\Membership;
use App\Models\Unit;
use App\Models\User;
use App\Support\Phone;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Resident import from a CSV, in two steps (#15): preview() checks every
 * line and writes nothing; commit() gets the same file, checks it again
 * and applies the lines without errors. The natural key is (phone, unit):
 * sending the same file twice changes nothing the second time.
 *
 * Columns, by header name (any order, accents and case ignored): nome,
 * telefone, bloco, unidade and, optionally, vinculo. Separator ";" (Excel
 * in Portuguese) or ","; UTF-8 or Windows-1252.
 */
class ResidentImporter
{
    public const MAX_KILOBYTES = 1024;

    public const MAX_ROWS = 1000;

    private const COLUMNS = [
        'nome' => ['nome', 'name', 'nomecompleto', 'morador'],
        'telefone' => ['telefone', 'phone', 'celular', 'whatsapp', 'fone', 'tel'],
        'bloco' => ['bloco', 'block', 'torre'],
        'unidade' => ['unidade', 'unit', 'apto', 'apartamento', 'ap', 'numero'],
        'vinculo' => ['vinculo', 'relationship', 'tipo', 'perfil'],
    ];

    private const REQUIRED_COLUMNS = ['nome', 'telefone', 'unidade'];

    public function __construct(private readonly ResidentService $residents) {}

    /**
     * What the import would do, line by line, without writing anything.
     */
    public function preview(UploadedFile $file, string $condominiumId): array
    {
        $rows = $this->plan($this->read($file), $condominiumId);

        return $this->report($rows, applied: false);
    }

    /**
     * Apply the lines without errors, in one transaction. The condominium
     * row is locked so two commits of the same file do not race.
     */
    public function commit(UploadedFile $file, string $condominiumId): array
    {
        $records = $this->read($file);

        try {
            $rows = DB::transaction(fn () => $this->commitRecords($records, $condominiumId));
        } catch (UniqueConstraintViolationException) {
            // A resident saved in the panel between the check and the write
            // (POST /residents does not lock the condominium). Nothing was
            // applied; the commit is idempotent, so sending again is safe.
            throw ValidationException::withMessages(['file' => 'Os cadastros mudaram durante a importação. Envie o arquivo de novo.']);
        }

        return $this->report($rows, applied: true);
    }

    private function commitRecords(array $records, string $condominiumId): array
    {
        Condominium::whereKey($condominiumId)->lockForUpdate()->first();

        $rows = $this->plan($records, $condominiumId);

        foreach ($rows as $row) {
            if ($row['status'] !== 'error') {
                $this->apply($row, $condominiumId);
            }
        }

        return $rows;
    }

    /**
     * The data lines of the file, each with its line number and the
     * cells by column name. File-level problems are a 422 on "file".
     *
     * @return list<array{line: int, data: array<string, string>}>
     */
    private function read(UploadedFile $file): array
    {
        $content = (string) file_get_contents($file->getRealPath());
        $content = preg_replace('/^\xEF\xBB\xBF/', '', $content);

        if (! mb_check_encoding($content, 'UTF-8')) {
            $content = mb_convert_encoding($content, 'UTF-8', 'Windows-1252');
        }

        $stream = fopen('php://temp', 'r+');
        fwrite($stream, $content);
        rewind($stream);

        $firstLine = strtok($content, "\r\n") ?: '';
        $delimiter = substr_count($firstLine, ';') >= substr_count($firstLine, ',') ? ';' : ',';

        $header = fgetcsv($stream, null, $delimiter, '"', '');
        $columns = $this->columns($header ?: []);

        $records = [];
        $line = 1;

        while (($cells = fgetcsv($stream, null, $delimiter, '"', '')) !== false) {
            $line++;

            if ($cells === [null] || trim(implode('', $cells)) === '') {
                continue;
            }

            if (count($records) >= self::MAX_ROWS) {
                fclose($stream);
                throw ValidationException::withMessages(['file' => 'O arquivo pode ter no máximo '.self::MAX_ROWS.' moradores.']);
            }

            $data = [];
            foreach (array_keys(self::COLUMNS) as $name) {
                $index = $columns[$name] ?? null;
                $data[$name] = $index === null ? '' : trim((string) ($cells[$index] ?? ''));
            }

            $records[] = ['line' => $line, 'data' => $data];
        }

        fclose($stream);

        if ($records === []) {
            throw ValidationException::withMessages(['file' => 'O arquivo não tem nenhum morador.']);
        }

        return $records;
    }

    /**
     * Column name => index in the header line.
     *
     * @return array<string, int>
     */
    private function columns(array $header): array
    {
        $columns = [];

        foreach ($header as $index => $cell) {
            $key = preg_replace('/[^a-z]/', '', Str::lower(Str::ascii((string) $cell)));

            foreach (self::COLUMNS as $name => $aliases) {
                if (! isset($columns[$name]) && in_array($key, $aliases, true)) {
                    $columns[$name] = $index;
                }
            }
        }

        $missing = array_diff(self::REQUIRED_COLUMNS, array_keys($columns));

        if ($missing !== []) {
            throw ValidationException::withMessages([
                'file' => 'A primeira linha precisa ter os nomes das colunas. Faltando: '.implode(', ', $missing).'.',
            ]);
        }

        return $columns;
    }

    /**
     * Check each line and decide what it does: create, update (the
     * relationship), ignore, or nothing (error).
     */
    private function plan(array $records, string $condominiumId): array
    {
        $units = Unit::with('block')->where('condominium_id', $condominiumId)->get();
        $blocks = $units->pluck('block')->filter()->unique('id');
        $seen = [];

        return array_map(function (array $record) use ($units, $blocks, $condominiumId, &$seen) {
            $row = $record + ['status' => 'ok', 'action' => null, 'messages' => []];
            $data = $record['data'];
            $errors = [];

            if ($data['nome'] === '') {
                $errors[] = 'Nome em branco.';
            } elseif (mb_strlen($data['nome']) > 255) {
                $errors[] = 'Nome muito longo.';
            }

            $phone = null;
            if ($data['telefone'] === '') {
                $errors[] = 'Telefone em branco.';
            } elseif (! $phone = Phone::normalize($data['telefone'])) {
                $errors[] = 'Telefone inválido.';
            }

            [$unit, $unitError] = $this->findUnit($data['bloco'], $data['unidade'], $units, $blocks);
            if ($unitError) {
                $errors[] = $unitError;
            }

            $relationship = null;
            if ($data['vinculo'] !== '' && ! $relationship = MembershipRelationship::fromSpreadsheet($data['vinculo'])) {
                $errors[] = "Vínculo \"{$data['vinculo']}\" inválido. Use proprietário, inquilino ou dependente.";
            }

            if ($phone && $unit) {
                $key = $phone.'|'.$unit->id;
                if (isset($seen[$key])) {
                    $errors[] = "Repete a linha {$seen[$key]} (mesmo telefone e unidade).";
                } else {
                    $seen[$key] = $record['line'];
                }
            }

            if ($errors !== []) {
                return ['status' => 'error', 'messages' => $errors] + $row;
            }

            return $this->decide($row, $phone, $unit, $relationship, $condominiumId);
        }, $records);
    }

    /**
     * @return array{0: ?Unit, 1: ?string} the unit or the error
     */
    private function findUnit(string $block, string $number, Collection $units, Collection $blocks): array
    {
        if ($number === '') {
            return [null, 'Unidade em branco.'];
        }

        if ($block === '') {
            // A condominium with a single block may leave the column empty.
            if ($blocks->count() !== 1) {
                return [null, 'Bloco em branco.'];
            }
            $blockId = $blocks->first()->id;
        } else {
            $blockId = $blocks->first(fn ($candidate) => self::blockKey($candidate->name) === self::blockKey($block))?->id;

            if (! $blockId) {
                return [null, "Bloco \"{$block}\" não encontrado."];
            }
        }

        $unit = $units->first(fn (Unit $unit) => $unit->block_id === $blockId
            && self::unitKey($unit->number) === self::unitKey($number));

        return $unit ? [$unit, null] : [null, "Unidade \"{$number}\" não encontrada nesse bloco."];
    }

    private function decide(array $row, string $phone, Unit $unit, ?MembershipRelationship $relationship, string $condominiumId): array
    {
        $user = User::withTrashed()->where('phone_number', $phone)->first();
        $plan = ['phone' => $phone, 'unit_id' => $unit->id, 'relationship' => $relationship?->value, 'membership_id' => null];
        $messages = [];

        $links = $user
            ? Membership::where('user_id', $user->id)->where('condominium_id', $condominiumId)->get()
            : collect();

        if ($user?->trashed()) {
            // Not brought back by an import (#6): see ResidentService::findOrCreateUser().
            return ['status' => 'error', 'messages' => [ResidentService::PHONE_UNAVAILABLE]] + $row;
        }

        $active = $links->first(fn (Membership $m) => $m->is_active && $m->unit_id === $unit->id);
        $hadLinkHere = $links->contains(fn (Membership $m) => ! $m->is_active && $m->unit_id === $unit->id);

        if ($active) {
            $plan['membership_id'] = $active->id;

            if ($relationship && $active->role === EnumRoleUser::RESIDENT->value && $active->relationship !== $relationship->value) {
                $action = 'update';
                $messages[] = "Já cadastrado nesta unidade; o vínculo passa a ser {$relationship->label()}.";
            } else {
                $action = 'ignore';
                $messages[] = 'Já cadastrado nesta unidade; nada muda.';
            }
        } else {
            // As in the panel, someone coming back gets a new row; the
            // inactive one stays as history with its dates.
            $action = 'create';

            if ($hadLinkHere) {
                $messages[] = 'Já teve cadastro nesta unidade; será criado um novo vínculo.';
            }

            if ($links->contains(fn (Membership $m) => $m->is_active && $m->unit_id !== $unit->id)) {
                $messages[] = 'Este telefone já está em outra unidade; será criado mais um vínculo.';
            }
        }

        if (! Phone::isMobile($phone)) {
            $messages[] = ResidentService::NOT_MOBILE;
        }

        return [
            'status' => $messages === [] ? 'ok' : 'warning',
            'action' => $action,
            'messages' => $messages,
            'plan' => $plan,
        ] + $row;
    }

    private function apply(array $row, string $condominiumId): void
    {
        $plan = $row['plan'];

        match ($row['action']) {
            'create' => Membership::create([
                'user_id' => $this->residents->findOrCreateUser($plan['phone'], $row['data']['nome'])->id,
                'condominium_id' => $condominiumId,
                'unit_id' => $plan['unit_id'],
                'role' => EnumRoleUser::RESIDENT->value,
                'relationship' => $plan['relationship'],
                'display_name' => $row['data']['nome'],
                'is_active' => true,
                'starts_at' => now(),
            ]),
            'update' => Membership::whereKey($plan['membership_id'])->update(['relationship' => $plan['relationship']]),
            default => null,
        };
    }

    private function report(array $rows, bool $applied): array
    {
        $rows = array_map(fn (array $row) => [
            'line' => $row['line'],
            'data' => $row['data'],
            'status' => $row['status'],
            'action' => $row['action'],
            'messages' => $row['messages'],
        ], $rows);

        $count = fn (string $field, string $value) => count(array_filter($rows, fn ($row) => $row[$field] === $value));

        return [
            'applied' => $applied,
            'summary' => [
                'total' => count($rows),
                'ok' => $count('status', 'ok'),
                'warning' => $count('status', 'warning'),
                'error' => $count('status', 'error'),
                'create' => $count('action', 'create'),
                'update' => $count('action', 'update'),
                'ignore' => $count('action', 'ignore'),
            ],
            'rows' => $rows,
        ];
    }

    /** "Bloco A", "bloco a", "A" and "Bl. A" are the same block. */
    private static function blockKey(string $name): string
    {
        $key = Str::lower(Str::ascii(trim($name)));
        $key = preg_replace('/^(bloco|bl|torre)\b\.?\s*/', '', $key);

        return preg_replace('/[^a-z0-9]/', '', $key);
    }

    /** "101", "Apto 101" and "ap. 101" are the same unit. */
    private static function unitKey(string $number): string
    {
        $key = Str::lower(Str::ascii(trim($number)));
        $key = preg_replace('/^(apartamento|apto|apt|ap|unidade|casa)\b\.?\s*/', '', $key);

        return preg_replace('/[^a-z0-9]/', '', $key);
    }
}
