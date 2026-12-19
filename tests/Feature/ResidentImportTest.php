<?php

use App\Models\Block;
use App\Models\Condominium;
use App\Models\Membership;
use App\Models\Unit;
use App\Models\User;
use App\Services\Residents\ResidentImporter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
| #15: CSV import in two steps. The preview checks every line and writes
| nothing; the commit gets the same file and applies the lines without
| errors. Key (phone, unit): the same file twice does not duplicate.
| All phones here are fictitious.
*/

beforeEach(function () {
    $this->condo = Condominium::factory()->create();
    $this->blockA = Block::factory()->create(['condominium_id' => $this->condo->id, 'name' => 'Bloco A']);
    $this->blockB = Block::factory()->create(['condominium_id' => $this->condo->id, 'name' => 'Bloco B']);
    $this->a101 = Unit::factory()->create(['condominium_id' => $this->condo->id, 'block_id' => $this->blockA->id, 'number' => '101']);
    $this->a102 = Unit::factory()->create(['condominium_id' => $this->condo->id, 'block_id' => $this->blockA->id, 'number' => '102']);
    $this->b201 = Unit::factory()->create(['condominium_id' => $this->condo->id, 'block_id' => $this->blockB->id, 'number' => '201']);
    $this->syndic = User::factory()->create();
    Membership::factory()->syndic()->create(['user_id' => $this->syndic->id, 'condominium_id' => $this->condo->id]);
});

function csvFile(string $content, string $name = 'moradores.csv'): UploadedFile
{
    return UploadedFile::fake()->createWithContent($name, $content);
}

function importAs(Condominium $condo, User $user, string $step, UploadedFile $file): Illuminate\Testing\TestResponse
{
    return actingAsJwt($user, ['X-Condo-Id' => $condo->id])
        ->post('/api/v1/residents/import/'.$step, ['file' => $file]);
}

function goodCsv(): string
{
    return "nome;telefone;bloco;unidade;vinculo\n"
        ."Ana Teste;(11) 98765-1001;A;101;Proprietário\n"
        ."Bruno Teste;11987651002;Bloco A;Apto 102;inquilino\n"
        ."Carla Teste;+55 11 98765-1003;b;201;\n";
}

test('the preview checks every line and writes nothing', function () {
    $response = importAs($this->condo, $this->syndic, 'preview', csvFile(goodCsv()));

    $response->assertOk()
        ->assertJsonPath('data.applied', false)
        ->assertJsonPath('data.summary.total', 3)
        ->assertJsonPath('data.summary.ok', 3)
        ->assertJsonPath('data.summary.create', 3)
        ->assertJsonPath('data.rows.0.line', 2)
        ->assertJsonPath('data.rows.0.status', 'ok')
        ->assertJsonPath('data.rows.0.action', 'create')
        ->assertJsonPath('data.rows.1.data.unidade', 'Apto 102');

    expect(User::where('phone_number', 'like', '+55119876510%')->count())->toBe(0)
        ->and(Membership::where('role', 'resident')->count())->toBe(0);
});

test('the commit creates the residents and sending the file again changes nothing', function () {
    importAs($this->condo, $this->syndic, 'commit', csvFile(goodCsv()))
        ->assertOk()
        ->assertJsonPath('data.applied', true)
        ->assertJsonPath('data.summary.create', 3);

    $ana = User::where('phone_number', '+5511987651001')->firstOrFail();
    $membership = Membership::where('user_id', $ana->id)->firstOrFail();
    expect($ana->full_name)->toBe('Ana Teste')
        ->and($membership->unit_id)->toBe($this->a101->id)
        ->and($membership->relationship)->toBe('owner')
        ->and($membership->is_active)->toBeTrue()
        ->and($membership->starts_at)->not->toBeNull();

    expect(Membership::where('user_id', User::where('phone_number', '+5511987651003')->value('id'))->value('relationship'))->toBeNull();

    importAs($this->condo, $this->syndic, 'commit', csvFile(goodCsv()))
        ->assertOk()
        ->assertJsonPath('data.summary.create', 0)
        ->assertJsonPath('data.summary.ignore', 3)
        ->assertJsonPath('data.rows.0.status', 'warning');

    expect(Membership::where('condominium_id', $this->condo->id)->where('role', 'resident')->count())->toBe(3)
        ->and(User::where('phone_number', 'like', '+55119876510%')->count())->toBe(3);
});

test('each line gets its own errors and the commit skips only those', function () {
    $otherCondo = Condominium::factory()->create();
    $otherBlock = Block::factory()->create(['condominium_id' => $otherCondo->id, 'name' => 'Bloco Z']);
    Unit::factory()->create(['condominium_id' => $otherCondo->id, 'block_id' => $otherBlock->id, 'number' => '999']);

    $csv = "Nome,Telefone,Bloco,Unidade,Vínculo\n"
        ."Ana Teste,11987651001,A,101,\n"
        .",9999-8888,A,101,\n"
        ."Unidade Alheia,11987651004,Z,999,\n"
        ."Bloco Certo,11987651005,A,999,\n"
        ."Vinculo Ruim,11987651006,A,102,sobrinho\n"
        ."Ana Repetida,11987651001,A,101,\n"
        ."Sem Bloco,11987651007,,101,\n";

    $response = importAs($this->condo, $this->syndic, 'preview', csvFile($csv));

    $response->assertOk()
        ->assertJsonPath('data.summary.total', 7)
        ->assertJsonPath('data.summary.ok', 1)
        ->assertJsonPath('data.summary.error', 6)
        ->assertJsonPath('data.rows.1.line', 3)
        ->assertJsonPath('data.rows.1.messages', ['Nome em branco.', 'Telefone inválido.'])
        ->assertJsonPath('data.rows.2.messages', ['Bloco "Z" não encontrado.'])
        ->assertJsonPath('data.rows.3.messages', ['Unidade "999" não encontrada nesse bloco.'])
        ->assertJsonPath('data.rows.4.messages.0', 'Vínculo "sobrinho" inválido. Use proprietário, inquilino ou dependente.')
        ->assertJsonPath('data.rows.5.messages', ['Repete a linha 2 (mesmo telefone e unidade).'])
        ->assertJsonPath('data.rows.6.messages', ['Bloco em branco.']);

    importAs($this->condo, $this->syndic, 'commit', csvFile($csv))
        ->assertOk()
        ->assertJsonPath('data.summary.create', 1)
        ->assertJsonPath('data.summary.error', 6);

    expect(Membership::where('role', 'resident')->count())->toBe(1)
        ->and(User::where('phone_number', '+5511987651004')->exists())->toBeFalse();
});

test('a phone already in the condominium is updated, or gets a new link after leaving', function () {
    $ana = User::factory()->create(['full_name' => 'Ana Teste', 'phone_number' => '+5511987651001']);
    Membership::factory()->resident()->create(['user_id' => $ana->id, 'condominium_id' => $this->condo->id, 'unit_id' => $this->a101->id, 'relationship' => 'tenant']);
    $bruno = User::factory()->create(['full_name' => 'Bruno Teste', 'phone_number' => '+5511987651002']);
    $old = Membership::factory()->resident()->inactive()->create(['user_id' => $bruno->id, 'condominium_id' => $this->condo->id, 'unit_id' => $this->a102->id, 'ends_at' => now()]);

    $response = importAs($this->condo, $this->syndic, 'preview', csvFile(goodCsv()));

    $response->assertJsonPath('data.rows.0.action', 'update')
        ->assertJsonPath('data.rows.0.status', 'warning')
        ->assertJsonPath('data.rows.1.action', 'create')
        ->assertJsonPath('data.rows.1.messages', ['Já teve cadastro nesta unidade; será criado um novo vínculo.'])
        ->assertJsonPath('data.rows.2.action', 'create');

    importAs($this->condo, $this->syndic, 'commit', csvFile(goodCsv()))->assertOk();

    // Same rule as POST /residents: the old link stays as history.
    expect(Membership::where('user_id', $ana->id)->count())->toBe(1)
        ->and(Membership::where('user_id', $ana->id)->value('relationship'))->toBe('owner')
        ->and($old->fresh()->is_active)->toBeFalse()
        ->and($old->fresh()->ends_at)->not->toBeNull()
        ->and(Membership::where('user_id', $bruno->id)->where('is_active', true)->value('relationship'))->toBe('tenant')
        ->and(Membership::where('user_id', $bruno->id)->count())->toBe(2);
});

test('a person known elsewhere gets a new link with the name typed here', function () {
    $other = Condominium::factory()->create();
    $person = User::factory()->create(['full_name' => 'Nome Original', 'phone_number' => '+5511987651001']);
    Membership::factory()->resident()->create(['user_id' => $person->id, 'condominium_id' => $other->id]);
    Membership::factory()->resident()->create(['user_id' => $person->id, 'condominium_id' => $this->condo->id, 'unit_id' => $this->b201->id]);

    importAs($this->condo, $this->syndic, 'preview', csvFile("nome;telefone;bloco;unidade\nOutro Nome;11987651001;A;101\n"))
        ->assertJsonPath('data.rows.0.action', 'create')
        // Nothing tells that the phone has another name elsewhere.
        ->assertJsonPath('data.rows.0.messages', [
            'Este telefone já está em outra unidade; será criado mais um vínculo.',
        ]);

    importAs($this->condo, $this->syndic, 'commit', csvFile("nome;telefone;bloco;unidade\nOutro Nome;11987651001;A;101\n"))->assertOk();

    expect($person->fresh()->full_name)->toBe('Nome Original')
        ->and(Membership::where('user_id', $person->id)->count())->toBe(3);

    actingAsJwt($this->syndic, ['X-Condo-Id' => $this->condo->id])
        ->getJson('/api/v1/residents?unit_id='.$this->a101->id)
        ->assertJsonPath('data.0.full_name', 'Outro Nome');
});

test('a deleted person is not brought back by an import', function () {
    User::factory()->create(['phone_number' => '+5511987651001'])->delete();

    importAs($this->condo, $this->syndic, 'commit', csvFile("nome;telefone;bloco;unidade\nAna;11987651001;A;101\n"))
        ->assertOk()
        ->assertJsonPath('data.rows.0.status', 'error')
        ->assertJsonPath('data.rows.0.messages', ['Este telefone não pode ser usado neste cadastro.']);

    expect(User::withTrashed()->where('phone_number', '+5511987651001')->first()->trashed())->toBeTrue();
});

test('a landline is accepted with a warning', function () {
    importAs($this->condo, $this->syndic, 'preview', csvFile("nome;telefone;bloco;unidade\nFixo;(11) 3333-4444;A;101\n"))
        ->assertJsonPath('data.rows.0.status', 'warning')
        ->assertJsonPath('data.rows.0.action', 'create')
        ->assertJsonPath('data.rows.0.messages', ['Este número não parece ser de celular. Confira se ele tem WhatsApp.']);
});

test('a link saved meanwhile makes the commit a 422, with nothing applied', function () {
    // Simulates a POST /residents between the check and the write.
    Membership::created(function (Membership $membership) {
        static $once = false;
        if (! $once && $membership->display_name === 'Ana Teste') {
            $once = true;
            DB::table('memberships')->insert([
                'id' => (string) Str::uuid(), 'user_id' => $membership->user_id, 'condominium_id' => $membership->condominium_id,
                'unit_id' => $membership->unit_id, 'role' => 'resident', 'is_active' => true,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    });

    importAs($this->condo, $this->syndic, 'commit', csvFile(goodCsv()))
        ->assertUnprocessable()
        ->assertJsonPath('errors.file.0', 'Os cadastros mudaram durante a importação. Envie o arquivo de novo.');

    expect(Membership::where('role', 'resident')->count())->toBe(0);
});

test('the import touches only the condominium of the session', function () {
    $otherCondo = Condominium::factory()->create();
    $otherSyndic = User::factory()->create();
    Membership::factory()->syndic()->create(['user_id' => $otherSyndic->id, 'condominium_id' => $otherCondo->id]);

    // Same block and unit names, other condominium: not found there.
    importAs($otherCondo, $otherSyndic, 'commit', csvFile(goodCsv()))
        ->assertOk()
        ->assertJsonPath('data.summary.error', 3);

    expect(Membership::where('condominium_id', $otherCondo->id)->where('role', 'resident')->count())->toBe(0);

    // The X-Condo-Id of a condominium where the user is not syndic.
    // The test app reuses the JWT parser and guard; reset them (see RateLimitTest).
    app()->forgetInstance('tymon.jwt');
    app('auth')->forgetGuards();
    importAs($otherCondo, $this->syndic, 'preview', csvFile(goodCsv()))->assertForbidden();
});

test('a Windows-1252 file with comma and a single block works', function () {
    $condo = Condominium::factory()->create();
    $block = Block::factory()->create(['condominium_id' => $condo->id, 'name' => 'Único']);
    Unit::factory()->create(['condominium_id' => $condo->id, 'block_id' => $block->id, 'number' => '5']);
    $syndic = User::factory()->create();
    Membership::factory()->syndic()->create(['user_id' => $syndic->id, 'condominium_id' => $condo->id]);

    $csv = mb_convert_encoding("Nome,Telefone,Unidade,Vínculo\nJoão Ação,11987651008,5,Dependente\n", 'Windows-1252', 'UTF-8');

    importAs($condo, $syndic, 'commit', csvFile($csv))
        ->assertOk()
        ->assertJsonPath('data.summary.create', 1)
        ->assertJsonPath('data.rows.0.data.nome', 'João Ação');

    expect(User::where('phone_number', '+5511987651008')->value('full_name'))->toBe('João Ação');
});

test('file-level problems are a 422 on file', function (string $content, string $message) {
    importAs($this->condo, $this->syndic, 'preview', csvFile($content))
        ->assertUnprocessable()
        ->assertJsonPath('errors.file.0', $message);
})->with([
    'no header' => ["Ana;11987651001;A;101\n", 'A primeira linha precisa ter os nomes das colunas. Faltando: nome, telefone, unidade.'],
    'only the header' => ["nome;telefone;bloco;unidade\n", 'O arquivo não tem nenhum morador.'],
]);

test('the number of lines and the size are limited', function () {
    $csv = "nome;telefone;bloco;unidade\n".str_repeat("Ana;11987651001;A;101\n", ResidentImporter::MAX_ROWS + 1);

    importAs($this->condo, $this->syndic, 'preview', csvFile($csv))
        ->assertUnprocessable()
        ->assertJsonPath('errors.file.0', 'O arquivo pode ter no máximo '.ResidentImporter::MAX_ROWS.' moradores.');

    importAs($this->condo, $this->syndic, 'preview', UploadedFile::fake()->create('grande.csv', ResidentImporter::MAX_KILOBYTES + 1, 'text/csv'))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('file');

    importAs($this->condo, $this->syndic, 'preview', UploadedFile::fake()->image('foto.png'))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('file');
});
