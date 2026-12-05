<?php

use App\Models\Business;
use App\Models\Location;
use App\Models\Printer;
use App\Models\User;
use App\Services\Agent\AgentPackage;
use Illuminate\Support\Facades\File;

beforeEach(function () {
    $this->dir = storage_path('framework/testing/agent-'.uniqid());
    File::ensureDirectoryExists($this->dir.'/tests');
    File::ensureDirectoryExists($this->dir.'/logs');
    File::put($this->dir.'/agent.py', 'print("agent")');
    File::put($this->dir.'/actualizar.cmd', '@echo off');
    // This computer's own: never shipped.
    File::put($this->dir.'/config.yaml', 'printer_name: Epson');
    File::put($this->dir.'/.env', 'AGENT_TOKEN=secret');
    File::put($this->dir.'/.env.produccion', 'AGENT_TOKEN=secret2');
    File::put($this->dir.'/state.json', '{}');
    File::put($this->dir.'/logs/agent.log', 'log');
    File::put($this->dir.'/tests/test_x.py', 'test');
    config(['agent.package_dir' => $this->dir]);

    $this->business = onBusiness(Business::factory()->create());
    $this->location = Location::factory()->create(['business_id' => $this->business->id]);
    $this->printer = Printer::factory()->withToken('pa_epson')->create(['location_id' => $this->location->id, 'name' => 'Epson L3250']);
});

afterEach(function () {
    File::deleteDirectory($this->dir);
    File::deleteDirectory(storage_path('app/private/agent'));
});

/**
 * @return list<string>
 */
function zipNames(string $path): array
{
    $zip = new ZipArchive;
    $zip->open($path);
    $names = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $names[] = $zip->getNameIndex($i);
    }
    sort($names);

    return $names;
}

it('packs the agent without this computer\'s settings, with its version', function () {
    $package = new AgentPackage;
    $zip = $package->zip();

    expect(zipNames($zip))->toBe(['VERSION', 'actualizar.cmd', 'agent.py']);
    $archive = new ZipArchive;
    $archive->open($zip);
    expect(trim($archive->getFromName('VERSION')))->toBe($package->version());
});

it('changes the version only when the agent changes', function () {
    $before = (new AgentPackage)->version();
    File::put($this->dir.'/config.yaml', 'printer_name: Brother');
    expect((new AgentPackage)->version())->toBe($before);

    File::put($this->dir.'/agent.py', 'print("agent 2")');
    expect((new AgentPackage)->version())->not->toBe($before);
});

it('tells the agent the newest version and gives it the package', function () {
    $this->getJson(route('agent.update'))->assertUnauthorized();

    $info = $this->withToken('pa_epson')->getJson(route('agent.update'))->assertOk()->json();
    expect($info['version'])->toBe((new AgentPackage)->version())
        ->and($info['sha256'])->toBe(hash_file('sha256', (new AgentPackage)->zip()));

    $this->withToken('pa_epson')->get(route('agent.update.package'))
        ->assertOk()
        ->assertDownload('agente-impresion.zip');
});

it('lets the counter download the agent and shows which computers need the update', function () {
    $operator = User::factory()->create(['business_id' => $this->business->id]);
    $this->get(route('operator.print-jobs.agent'))->assertRedirect();

    $this->withToken('pa_epson')->postJson(route('agent.heartbeat'), ['agent_version' => 'viejo'])->assertOk();
    expect($this->printer->fresh()->agent_version)->toBe('viejo');
    $this->actingAs($operator)->get(route('operator.print-jobs.index'))
        ->assertSee('Descargar versión nueva')
        ->assertSee('hay una versión nueva');

    $this->withToken('pa_epson')->postJson(route('agent.heartbeat'), ['agent_version' => (new AgentPackage)->version()])->assertOk();
    $this->actingAs($operator)->get(route('operator.print-jobs.index'))
        ->assertSee('al día')
        ->assertSee('Descargar agente')
        ->assertDontSee('Descargar versión nueva');

    $this->actingAs($operator)->get(route('operator.print-jobs.agent'))->assertOk()->assertDownload('agente-impresion.zip');
});
