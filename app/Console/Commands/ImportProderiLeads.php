<?php

namespace App\Console\Commands;

use Illuminate\Support\Str;
use Webkul\User\Models\User;

/**
 * PRODERI's run of the Bitrix24 "Negociaciones" import. Same mechanics as
 * ImportBitrixLeads (idempotent by `bitrix_deal_id`, dry-run unless
 * --commit), pointed at PRODERI's installation: the pipeline and the users
 * already exist there and nothing is created for them.
 *
 * Scope agreed with the client (2026-09-29): only rows owned by Laura Niño
 * Florez and Rolando Medina — the 14 rows of reps without an account here
 * (ACOFICUM's, and others) are left out. Rows with no "Origen" are
 * filed under WhatsApp. Stage probabilities are left as configured.
 */
class ImportProderiLeads extends ImportBitrixLeads
{
    protected $signature = 'crm:import-proderi-leads
        {path=excel-import/Proderi.csv : Ruta al CSV exportado de Bitrix24}
        {--commit : Sin este flag, no se escribe nada (solo reporte)}
        {--limit= : Procesar solo las primeras N filas en alcance (para pruebas)}';

    protected $description = 'Importa negociaciones de Bitrix24 (CSV) a la instalación de PRODERI';

    /** Unused here: users are matched by name (OWNER_NAMES), never created. */
    protected const OWNER_EMAILS = [];

    /** Bitrix "Responsable" -> name of the existing Krayin user. */
    protected const OWNER_NAMES = [
        'Laura Niño Florez' => 'Laura Niño Florez',
        'Rolando Medina Perdomo' => 'Rolando Medina',
    ];

    protected const PIPELINE_NAME = 'VENTAS - PRODERI';

    /**
     * Bitrix stage label -> [code, probability] as they exist in the
     * pipeline. Only the labels matter for matching, and they are compared
     * ignoring accents, case and punctuation ("PROSPECCIÓN/PROPUESTA" is
     * "Prospeccion / Propuesta" in the installation).
     */
    protected const STAGES = [
        'CONTACTO INICIAL' => ['new', 100],
        'EVALUACIÓN DE PROPUESTA' => ['follow-up', 100],
        'PROSPECCIÓN/PROPUESTA' => ['prospect', 100],
    ];

    protected const SOURCE_MAP = [
        '[whatcrm] WhatsApp - PRODERI SAS Whatsapp' => 'WhatsApp',
        '57|BITRIX_WHATCRM_NET_70680444' => 'WhatsApp',
        '39|FBINSTAGRAMDIRECT' => 'Facebook/Instagram',
        'Pagina Web Acoficum' => 'Web',
        'Contacto via Telefonica' => 'Teléfono',
        'EMAIL' => 'Correo Electrónico',
        'UC_W77AXT' => 'Otro (Bitrix)',
    ];

    /** Also what a blank "Origen" resolves to. */
    protected const DEFAULT_SOURCE = 'WhatsApp';

    /** @var array<string,int> Responsable => rows left out */
    protected array $outOfScope = [];

    public function handle(): int
    {
        try {
            $status = parent::handle();
        } catch (\RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        if ($this->outOfScope) {
            $this->newLine();
            $this->info('Fuera de alcance ('.array_sum($this->outOfScope).' filas, no se importan):');

            foreach ($this->outOfScope as $name => $count) {
                $this->line("  {$count}  ".($name ?: '(sin responsable)'));
            }
        }

        return $status;
    }

    protected function inScope(string $responsable): bool
    {
        if (isset(static::OWNER_NAMES[$responsable])) {
            return true;
        }

        $this->outOfScope[$responsable] = ($this->outOfScope[$responsable] ?? 0) + 1;

        return false;
    }

    /**
     * Schema changes only happen with --commit; a dry-run reports what is
     * missing. Both installers are idempotent.
     */
    protected function prepareAttributes(): void
    {
        if ($this->commit) {
            $this->call('crm:install-sales-attributes');
            $this->call('crm:install-contact-attributes');

            return;
        }

        foreach ([['leads', 'fecha_venta'], ['persons', 'numero_documento']] as [$entity, $code]) {
            if (! $this->attributeRepository->findOneWhere(['code' => $code, 'entity_type' => $entity])) {
                $this->line("  + atributo {$code} ({$entity}) se crearía");
            }
        }
    }

    protected function resolveOwners(): void
    {
        $this->info('USUARIOS:');

        foreach (static::OWNER_NAMES as $csvName => $userName) {
            $user = User::where('name', $userName)->first();

            if (! $user) {
                throw new \RuntimeException("No existe el usuario \"{$userName}\" ({$csvName}) en esta instalación.");
            }

            $this->line("  = {$csvName} -> {$user->name} (id={$user->id})");

            $this->ownerIds[$csvName] = $user->id;
        }
    }

    protected function resolvePipeline(): void
    {
        $this->info('PIPELINE:');

        $pipeline = $this->pipelineRepository->findOneByField('name', static::PIPELINE_NAME);

        if (! $pipeline) {
            throw new \RuntimeException('No existe el pipeline "'.static::PIPELINE_NAME.'" en esta instalación.');
        }

        $this->pipelineId = $pipeline->id;

        $this->line('  = '.static::PIPELINE_NAME." (id={$pipeline->id})");

        $installed = [];

        foreach ($pipeline->stages as $stage) {
            $installed[$this->normalize($stage->name)] = $stage;
        }

        foreach (array_keys(static::STAGES) as $csvName) {
            $stage = $installed[$this->normalize($csvName)] ?? null;

            if (! $stage) {
                throw new \RuntimeException("El pipeline no tiene una etapa equivalente a \"{$csvName}\".");
            }

            $this->line("  = {$csvName} -> {$stage->name} (id={$stage->id})");

            $this->stageIds[$csvName] = $stage->id;
            $this->stageCodes[$csvName] = $stage->code;
        }
    }

    /**
     * The colombian ID number, when the export carries one. The document
     * type ("Cédula de ciudadanía" / "NIT") has no field of its own here.
     */
    protected function extraPersonData(array $row): array
    {
        $document = $this->col($row, 'Contacto: Numero de identificación');

        return $document === '' ? [] : ['numero_documento' => $document];
    }

    /**
     * 573107004293 is on 252 of the 470 rows: the WhatsApp line PRODERI itself
     * uses, appended to each contact by the Bitrix connector. Stored, it
     * would tie hundreds of unrelated people to one number.
     */
    protected function ignoredNumbers(): array
    {
        return ['573107004293'];
    }

    protected function normalize(string $label): string
    {
        return preg_replace('/[^a-z0-9]+/', '', Str::lower(Str::ascii($label)));
    }
}
