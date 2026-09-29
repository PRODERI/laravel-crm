<?php

namespace App\Console\Commands;

use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Webkul\Attribute\Repositories\AttributeRepository;
use Webkul\Attribute\Repositories\AttributeValueRepository;
use Webkul\Contact\Repositories\PersonRepository;
use Webkul\Lead\Repositories\LeadRepository;
use Webkul\Lead\Repositories\PipelineRepository;
use Webkul\Lead\Repositories\SourceRepository;
use Webkul\Lead\Repositories\TypeRepository;
use Webkul\User\Models\Role;
use Webkul\User\Models\User;

/**
 * Import of the Bitrix24 "Negociaciones" CSV export into Krayin, scoped to
 * ACOFICUM's "GESTION AFILIADOS" pipeline. Safe to re-run: a row whose
 * `bitrix_deal_id` already exists as a Lead updates that Lead (stage,
 * fechas, campos personalizados) instead of being skipped or duplicated —
 * antes de 2026-09-22 se omitía en silencio, lo que le impedía promover un
 * lead abierto a "Cerrado Ganado" simplemente reimportando (ver
 * conciliación 2026-09-21).
 *
 * Scope agreed with the client (2026-09-19): only rows owned by Daniel
 * Arroyo or Mariana Marquez — the only two reps with a real account on
 * production so far — and never the ~150 rows Bitrix exported with every
 * field literally "oculto" (no usable data, access-restricted at export
 * time). The other reps' rows stay in the CSV for a later pass once their
 * accounts exist.
 *
 * Runs in dry-run mode (report only, no writes) unless --commit is passed,
 * so a rehearsal against a throwaway/local database never has to be
 * "undone" before the real run against production. Dry-run now looks up
 * existing `bitrix_deal_id`s too (not just commit mode), so its report of
 * "Creados" vs "Actualizados" matches what --commit will actually do.
 */
class ImportBitrixLeads extends Command
{
    protected $signature = 'crm:import-bitrix-leads
        {path=migracion.csv : Ruta al CSV exportado de Bitrix24}
        {--commit : Sin este flag, no se escribe nada (solo reporte)}
        {--limit= : Procesar solo las primeras N filas en alcance (para pruebas)}';

    protected $description = 'Importa negociaciones de Bitrix24 (CSV) a Krayin, filtrado a Daniel Arroyo / Mariana Marquez';

    /**
     * Bitrix rep name -> Krayin user email. The only two reps with a real
     * account on production as of this migration.
     */
    protected const OWNER_EMAILS = [
        'Daniel Arroyo' => 'acomercial@acoficum.org',
        'Mariana Marquez' => 'ccomercial@acoficum.org',
    ];

    protected const PIPELINE_NAME = 'GESTION AFILIADOS - ACOFICUM';

    /**
     * Bitrix stage label -> [code, probability]. Names are kept identical
     * to Bitrix's own labels so the CSV's "Etapa" column matches by exact
     * string, no fuzzy translation to get wrong. Ganado/Perdido are added
     * for forward use — no historical row needs them, "Cerrado" is "no"
     * for every in-scope row.
     */
    protected const STAGES = [
        'BANDEJA DE ENTRADA' => ['bandeja-entrada', 10],
        'RE-MARKETING' => ['re-marketing', 20],
        'EN GESTIÓN' => ['en-gestion', 40],
        'AFILIACIÓN GRATUITA' => ['afiliacion-gratuita', 60],
        'SEGUIMIENTO DE PROPUESTA' => ['seguimiento-propuesta', 75],
        'PENDIENTE DE PAGO' => ['pendiente-pago', 90],
        /**
         * "CERRADO GANADO" is a real Bitrix stage — it only showed up once
         * the client sent the complete export; the first CSV had these
         * rows blanked out ("oculto"). No "CERRADO PERDIDO" has appeared in
         * the data seen so far, but the stage is added anyway so a rep can
         * actually mark a deal lost going forward.
         */
        'CERRADO GANADO' => ['won', 100],
        'CERRADO PERDIDO' => ['lost', 0],
    ];

    /**
     * Bitrix "Origen" value -> Krayin Source name. Approved with the
     * client (2026-09-19): group the ~26 raw Bitrix values — several of
     * them untranslated internal codes — into clean categories instead of
     * creating one Source per code.
     */
    protected const SOURCE_MAP = [
        '[whatcrm] WhatsApp - Acoficum Whatsapp 324' => 'WhatsApp',
        '47|BITRIX_WHATCRM_NET_70680444' => 'WhatsApp',
        '49|BITRIX_WHATCRM_NET_70680444' => 'WhatsApp',
        '51|BITRIX_WHATCRM_NET_70680444' => 'WhatsApp',
        'Pagina Web Acoficum' => 'Web',
        'WEB' => 'Web',
        'UC_UHUGUU' => 'Otro (Bitrix)',
        'UC_D5XR3Z' => 'Otro (Bitrix)',
        'UC_KF74LA' => 'Otro (Bitrix)',
        'UC_AL5Y91' => 'Otro (Bitrix)',
        'OTHER' => 'Otro (Bitrix)',
        '42|FBINSTAGRAMDIRECT' => 'Facebook/Instagram',
        '40|FACEBOOKCOMMENTS' => 'Facebook/Instagram',
        '40|FACEBOOK' => 'Facebook/Instagram',
        'Instagram' => 'Facebook/Instagram',
        'EMAIL' => 'Correo Electrónico',
        'Camapañas Mailjet' => 'Correo Electrónico',
        'Chat en vivo - Acoficum Web' => 'Chat en vivo',
        'Cliente Existente' => 'Cliente Existente',
        'Referido Clientes' => 'Referido',
        'Referidos Acoficum' => 'Referido',
        'RECOMMENDATION' => 'Referido',
        'Agente Virtual Camila' => 'Agente Virtual',
        'Contacto via Telefonica' => 'Teléfono',
    ];

    protected const DEFAULT_SOURCE = 'Otro (Bitrix)';

    protected const LEAD_TYPE_NAME = 'Nuevo Negocio';

    /**
     * CSV column -> [custom attribute code, kind]. 'kind' is 'text' (raw
     * string), 'select' (resolve/auto-create option, store its id), 'price'
     * (numeric) or 'boolean' ("Si"/"No" -> 1/0).
     */
    protected const CUSTOM_FIELD_MAP = [
        'Tipo de Afiliado' => ['tipo_afiliado', 'select'],
        'Calificación del lead' => ['calificacion_lead', 'select'],
        'Nivel de Intencion' => ['nivel_intencion', 'select'],
        'Comentario' => ['comentario', 'text'],
        'Valor de la Venta Sin IVA' => ['valor_venta_sin_iva', 'price'],
        'Ref. Epayco' => ['ref_epayco', 'text'],
        'Numero de Factura' => ['numero_factura', 'text'],
        // Free text (who physically paid), not a category — see InstallSalesAttributes.
        'Pagado Por:' => ['pagado_por', 'text'],
        // "Si"/"No" in the source, not an amount — see InstallSalesAttributes.
        'Retencion' => ['retencion', 'boolean'],
    ];

    protected bool $commit = false;

    protected array $columnIndex = [];

    protected array $ownerIds = [];

    protected int $pipelineId;

    protected array $stageIds = [];

    protected array $stageCodes = [];

    protected array $sourceIds = [];

    protected int $leadTypeId;

    /** @var array<string,int> option label (lowercased) => option id, per attribute code */
    protected array $optionCache = [];

    /** @var array<string,int> bitrix contact id => krayin person id, this run */
    protected array $personCache = [];

    protected int $created = 0;

    protected int $updated = 0;

    protected int $skipped = 0;

    protected int $errors = 0;

    public function __construct(
        protected AttributeRepository $attributeRepository,
        protected AttributeValueRepository $attributeValueRepository,
        protected PersonRepository $personRepository,
        protected LeadRepository $leadRepository,
        protected PipelineRepository $pipelineRepository,
        protected SourceRepository $sourceRepository,
        protected TypeRepository $typeRepository,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $path = $this->argument('path');

        if (! is_file($path)) {
            $this->error("No encuentro el archivo: {$path}");

            return self::FAILURE;
        }

        $this->commit = (bool) $this->option('commit');

        $this->warn($this->commit
            ? '=== MODO COMMIT: se van a escribir datos ==='
            : '=== MODO DRY-RUN: solo reporte, nada se escribe (usa --commit para aplicar) ===');

        $this->line('Alcance: filas con Etapa != "oculto" y Responsable en '.implode(', ', array_keys(static::OWNER_EMAILS)));
        $this->newLine();

        $this->ensureAuxiliaryAttributes();
        $this->prepareAttributes();
        $this->newLine();

        $this->resolveOwners();
        $this->resolvePipeline();
        $this->resolveSources();
        $this->resolveLeadType();

        $this->newLine();
        $this->importRows($path);

        $this->newLine();
        $this->info('Creados: '.$this->created);
        $this->info('Actualizados (bitrix_deal_id ya existía): '.$this->updated);
        $this->info('Omitidos (responsable/etapa inválidos): '.$this->skipped);

        if ($this->errors) {
            $this->error('Errores: '.$this->errors);
        }

        if (! $this->commit) {
            $this->newLine();
            $this->warn('Nada se escribió. Volvé a correr con --commit para aplicar.');
        }

        return $this->errors ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Whether a row owned by $responsable belongs to this import. Overridden
     * by subclasses whose owners are matched some other way than by the
     * OWNER_EMAILS keys.
     */
    protected function inScope(string $responsable): bool
    {
        return isset(static::OWNER_EMAILS[$responsable]);
    }

    /**
     * Digits-only phone numbers that must never be stored on a contact — e.g.
     * the company's own line, which some exports append to every contact.
     *
     * @return string[]
     */
    protected function ignoredNumbers(): array
    {
        return [];
    }

    /** Custom attributes this import relies on, installed before any row is read. */
    protected function prepareAttributes(): void
    {
        $this->call('crm:install-sales-attributes');
    }

    /**
     * Extra Person attributes taken from the row, merged into the payload of
     * a Person that is about to be created. None by default.
     */
    protected function extraPersonData(array $row): array
    {
        return [];
    }

    /**
     * Two auxiliary text attributes — not part of the Bitrix sales fields
     * doc — that let this command be re-run safely: each Lead/Person keeps
     * the Bitrix id it came from, so a second run (or a partial one that
     * got interrupted) skips rows it already imported instead of
     * duplicating them.
     */
    protected function ensureAuxiliaryAttributes(): void
    {
        $defs = [
            ['leads', 'bitrix_deal_id', 'ID de negociación (Bitrix24)'],
            ['persons', 'bitrix_contact_id', 'ID de contacto (Bitrix24)'],
        ];

        foreach ($defs as [$entityType, $code, $name]) {
            $existing = $this->attributeRepository->findOneWhere(['code' => $code, 'entity_type' => $entityType]);

            if ($existing) {
                continue;
            }

            $this->line("  + atributo auxiliar {$code} ({$entityType})");

            if (! $this->commit) {
                continue;
            }

            $this->attributeRepository->create([
                'code' => $code,
                'name' => $name,
                'type' => 'text',
                'entity_type' => $entityType,
                'is_required' => 0,
                'is_unique' => 1,
                'quick_add' => 0,
                'is_user_defined' => 1,
            ]);
        }
    }

    protected function resolveOwners(): void
    {
        $this->info('USUARIOS:');

        /**
         * Prefer a restricted "Vendedor" role over whatever role happens to
         * be first — on an install with no such role yet (this local one,
         * today) a brand-new rep would otherwise get created with full
         * Administrator rights. Production already has one (id=2, "Agente
         * de Call Center", permission_type=custom).
         */
        $roleId = Role::where('name', 'Vendedor')->value('id')
            ?? Role::query()->value('id');

        foreach (static::OWNER_EMAILS as $name => $email) {
            $user = User::where('email', $email)->first();

            if ($user) {
                $this->line("  = {$name} <{$email}> ya existe (id={$user->id})");
            } else {
                $password = Str::password(16);

                $this->line("  + {$name} <{$email}> ".($this->commit ? "creado, password temporal: {$password}" : '(se crearía)'));

                if ($this->commit) {
                    $user = User::create([
                        'name' => $name,
                        'email' => $email,
                        'password' => bcrypt($password),
                        'role_id' => $roleId,
                        'status' => 1,
                        /**
                         * 'individual': each rep sees only their own leads
                         * in the funnel/kanban (Bouncer::getAuthorizedUserIds()).
                         * Note this only scopes *data visibility* — there is
                         * no restricted "Sales Rep" role yet, so whatever
                         * role is picked below still carries full admin
                         * capability (Settings, other users, deletes) if
                         * it's the only ("Administrador", permission_type
                         * all) role that exists.
                         */
                        'view_permission' => 'individual',
                    ]);
                }
            }

            $this->ownerIds[$name] = $user?->id ?? -1;
        }
    }

    protected function resolvePipeline(): void
    {
        $this->info('PIPELINE:');

        foreach (static::STAGES as $stageName => [$code, $probability]) {
            $this->stageCodes[$stageName] = $code;
        }

        $pipeline = $this->pipelineRepository->findOneByField('name', static::PIPELINE_NAME);

        if ($pipeline) {
            $this->line('  = '.static::PIPELINE_NAME.' ya existe (id='.$pipeline->id.')');

            $this->pipelineId = $pipeline->id;

            foreach ($pipeline->stages as $stage) {
                $this->stageIds[$stage->name] = $stage->id;
            }

            foreach (array_keys(static::STAGES) as $stageName) {
                if (! isset($this->stageIds[$stageName])) {
                    $this->warn("    falta la etapa \"{$stageName}\" en el pipeline existente — no se crea sola, revisar a mano");
                }
            }

            return;
        }

        $this->line('  + '.static::PIPELINE_NAME.' '.($this->commit ? 'creado, marcado como pipeline por defecto' : '(se crearía, como pipeline por defecto)'));

        if (! $this->commit) {
            $this->pipelineId = -1;

            $i = -1;
            foreach (array_keys(static::STAGES) as $stageName) {
                $this->stageIds[$stageName] = $i--;
            }

            return;
        }

        $stages = [];
        $order = 1;

        foreach (static::STAGES as $name => [$code, $probability]) {
            $stages[] = [
                'name' => $name,
                'code' => $code,
                'probability' => $probability,
                'sort_order' => $order++,
            ];
        }

        $pipeline = $this->pipelineRepository->create([
            'name' => static::PIPELINE_NAME,
            'is_default' => 1,
            'rotten_days' => 30,
            'stages' => $stages,
        ]);

        $this->pipelineId = $pipeline->id;

        foreach ($pipeline->stages as $stage) {
            $this->stageIds[$stage->name] = $stage->id;
        }
    }

    protected function resolveSources(): void
    {
        $this->info('ORÍGENES:');

        $needed = array_unique([...array_values(static::SOURCE_MAP), static::DEFAULT_SOURCE]);

        foreach ($needed as $name) {
            $source = $this->sourceRepository->findOneByField('name', $name);

            if ($source) {
                $this->line("  = {$name} (id={$source->id})");
                $this->sourceIds[$name] = $source->id;

                continue;
            }

            $this->line("  + {$name} ".($this->commit ? '(creado)' : '(se crearía)'));

            if ($this->commit) {
                $source = $this->sourceRepository->create(['name' => $name]);
                $this->sourceIds[$name] = $source->id;
            } else {
                $this->sourceIds[$name] = -1;
            }
        }
    }

    protected function resolveLeadType(): void
    {
        $type = $this->typeRepository->findOneByField('name', static::LEAD_TYPE_NAME)
            ?: $this->typeRepository->first();

        $this->leadTypeId = $type->id;

        $this->line('TIPO: '.$type->name." (id={$type->id})");
    }

    protected function importRows(string $path): void
    {
        $fh = fopen($path, 'r');
        $bom = fread($fh, 3);
        if ($bom !== "\xEF\xBB\xBF") {
            rewind($fh);
        }

        $header = fgetcsv($fh, 0, ';');
        $this->columnIndex = array_flip($header);

        $rowNumber = 1;
        $processed = 0;
        $limit = $this->option('limit') ? (int) $this->option('limit') : null;

        $bar = null;

        while (($row = fgetcsv($fh, 0, ';')) !== false) {
            $rowNumber++;

            $etapa = $this->col($row, 'Etapa');
            $responsable = $this->col($row, 'Responsable');

            if ($etapa === 'oculto') {
                continue;
            }

            if (! $this->inScope($responsable)) {
                continue;
            }

            if ($limit && $processed >= $limit) {
                break;
            }

            $processed++;

            try {
                $this->importRow($row, $rowNumber);
            } catch (\Throwable $e) {
                $this->errors++;
                $this->error("  fila {$rowNumber}: ".$e->getMessage());
            }

            if ($processed % 250 === 0) {
                $this->line("  ... {$processed} filas procesadas");
            }
        }

        fclose($fh);

        $this->line("Total filas procesadas: {$processed}");
    }

    protected function importRow(array $row, int $rowNumber): void
    {
        $bitrixDealId = $this->col($row, 'ID');

        /**
         * Se busca el lead existente también en dry-run (antes solo se
         * buscaba en commit, lo que hacía que el reporte de dry-run
         * mintiera "Creados: N" para filas que en realidad ya existían —
         * ver conciliación 2026-09-21). Si existe, la fila actualiza ese
         * lead en vez de crear uno nuevo: nunca duplica por bitrix_deal_id.
         */
        $existingLead = $bitrixDealId !== ''
            ? $this->leadRepository->getModel()
                ->newQuery()
                ->whereHas('attribute_values', function ($q) use ($bitrixDealId) {
                    $q->whereHas('attribute', fn ($q2) => $q2->where('code', 'bitrix_deal_id'))
                        ->where('text_value', $bitrixDealId);
                })
                ->first()
            : null;

        $ownerName = $this->col($row, 'Responsable');
        $ownerId = $this->ownerIds[$ownerName] ?? null;

        if (! $ownerId) {
            $this->skipped++;

            return;
        }

        $stageName = $this->col($row, 'Etapa');
        $stageId = $this->stageIds[$stageName] ?? null;

        if (! $stageId) {
            $this->skipped++;
            $this->warn("  fila {$rowNumber}: etapa \"{$stageName}\" sin mapear, omitida");

            return;
        }

        $personId = $this->resolvePerson($row, $ownerId);

        $origen = $this->col($row, 'Origen');
        $sourceName = static::SOURCE_MAP[$origen] ?? static::DEFAULT_SOURCE;
        $sourceId = $this->sourceIds[$sourceName] ?? $this->sourceIds[static::DEFAULT_SOURCE];

        $title = $this->col($row, 'Nombre de la negociación') ?: "Bitrix #{$bitrixDealId}";

        $data = [
            'title' => $title,
            'description' => $this->col($row, 'Descripción del evento') ?: null,
            'lead_value' => $this->parseMoney($this->col($row, 'Ingreso')),
            'status' => 1,
            'user_id' => $ownerId,
            'lead_pipeline_id' => $this->pipelineId,
            'lead_pipeline_stage_id' => $stageId,
            'lead_source_id' => $sourceId,
            'lead_type_id' => $this->leadTypeId,
            'expected_close_date' => $this->parseDate($this->col($row, 'Fecha de cierre'), false, 'Fecha de cierre'),
            'person' => ['id' => $personId],
            'entity_type' => 'leads',
            'bitrix_deal_id' => $bitrixDealId,
        ];

        /**
         * Krayin's own LeadRepository::update() sets closed_at when the
         * stage is won/lost, but create() doesn't — these rows are
         * historical closed deals, so that gets set explicitly here,
         * falling back to "Modificado" when "Fecha de cierre" is blank.
         *
         * Nota para el camino de UPDATE (lead ya existente): si acá queda
         * `null` (ni Fecha de cierre ni Modificado) y la etapa es won/lost,
         * `LeadRepository::update()` lo reemplaza igual por `now()` — es un
         * comportamiento propio del núcleo de Krayin, no de este comando.
         * No afecta ninguna fila de esta migración porque todas traen
         * alguna de las dos fechas.
         */
        if (in_array($this->stageCodes[$stageName] ?? null, ['won', 'lost'])) {
            $data['closed_at'] = $this->parseDate($this->col($row, 'Fecha de cierre'), false, 'Fecha de cierre')
                ?? $this->parseDate($this->col($row, 'Modificado'), true, 'Modificado');
        }

        foreach (static::CUSTOM_FIELD_MAP as $csvColumn => [$code, $kind]) {
            $value = $this->col($row, $csvColumn);

            if ($value === '') {
                continue;
            }

            $data[$code] = match ($kind) {
                'select' => $this->resolveOption($code, $value),
                'price' => $this->parseMoney($value),
                'boolean' => mb_strtolower($value) === 'si',
                default => $value,
            };
        }

        $fechaVenta = $this->col($row, 'Fecha de la Venta') ?: $this->col($row, 'Fecha De la Venta');
        if ($fechaVenta !== '') {
            $data['fecha_venta'] = $this->parseDate($fechaVenta, false, 'Fecha de la Venta');
        }

        if (! $this->commit) {
            $existingLead ? $this->updated++ : $this->created++;

            return;
        }

        if ($existingLead) {
            $lead = $this->leadRepository->update($data, $existingLead->id);
            $this->updated++;
        } else {
            $lead = $this->leadRepository->create($data);
            $this->created++;
        }

        $createdAt = $this->parseDate($this->col($row, 'Creado'), true, 'Creado');
        $updatedAt = $this->parseDate($this->col($row, 'Modificado'), true, 'Modificado') ?: $createdAt;

        if ($createdAt) {
            $lead->newQuery()->where('id', $lead->id)->update([
                'created_at' => $createdAt,
                'updated_at' => $updatedAt,
            ]);
        }
    }

    /**
     * Finds (in-memory cache, then DB by bitrix_contact_id) or creates the
     * Person for this row's Bitrix contact, so the same contact across
     * several deal rows becomes one Person, not one per row.
     */
    protected function resolvePerson(array $row, int $ownerId): ?int
    {
        $bitrixContactId = $this->col($row, 'Contacto: ID');

        if ($bitrixContactId !== '' && isset($this->personCache[$bitrixContactId])) {
            return $this->personCache[$bitrixContactId];
        }

        if (! $this->commit) {
            // Dry-run: don't hit the DB for a lookup that would create nothing.
            if ($bitrixContactId !== '') {
                $this->personCache[$bitrixContactId] = -1;
            }

            return null;
        }

        if ($bitrixContactId !== '') {
            $existing = $this->personRepository->getModel()
                ->newQuery()
                ->whereHas('attribute_values', function ($q) use ($bitrixContactId) {
                    $q->whereHas('attribute', fn ($q2) => $q2->where('code', 'bitrix_contact_id'))
                        ->where('text_value', $bitrixContactId);
                })
                ->first();

            if ($existing) {
                $this->personCache[$bitrixContactId] = $existing->id;

                return $existing->id;
            }
        }

        $firstName = $this->col($row, 'Contacto: Nombre');
        $lastName = $this->col($row, 'Contacto: Apellido');
        $name = trim("{$firstName} {$lastName}")
            ?: ($this->col($row, 'Contacto') ?: ($this->col($row, 'Nombre de la negociación') ?: 'Sin nombre'));

        $emails = [];
        foreach ([['Contacto: E-mail del trabajo', 'work'], ['Contacto: E-mail de la Casa', 'home']] as [$col, $label]) {
            $value = $this->col($row, $col);
            if ($value !== '' && filter_var($value, FILTER_VALIDATE_EMAIL)) {
                $emails[] = ['label' => $label, 'value' => $value];
            }
        }

        $numbers = [];
        $seen = [];
        foreach ([['Contacto: Móvil', 'work'], ['Contacto: Teléfono del trabajo', 'work'], ['Contacto: Teléfono de casa', 'home']] as [$col, $label]) {
            /**
             * A cell can hold several numbers ("+57300…, +57310…"). Stripping
             * non-digits from the whole cell glued them into one long,
             * unusable number, so each one is cleaned on its own.
             */
            foreach (preg_split('/[,;]+/', $this->col($row, $col)) as $part) {
                $value = preg_replace('/\D+/', '', $part);

                if ($value === '' || isset($seen[$value]) || in_array($value, $this->ignoredNumbers(), true)) {
                    continue;
                }

                $seen[$value] = true;
                $numbers[] = ['label' => $label, 'value' => $value];
            }
        }

        /**
         * Krayin's own PersonRepository::sanitizeRequestedPersonData() does
         * `$data['contact_numbers'][0]['value']` whenever the key is set at
         * all — an empty array (a contact with no phone, ~44 of them here)
         * throws "Undefined array key 0". Omitting the key entirely for a
         * phoneless contact sidesteps that branch instead of triggering it.
         */
        $personData = [
            'entity_type' => 'persons',
            'name' => $name,
            'emails' => $emails,
            'job_title' => $this->col($row, 'Contacto: Cargo') ?: null,
            'user_id' => $ownerId,
            'bitrix_contact_id' => $bitrixContactId ?: null,
        ];

        if ($numbers) {
            $personData['contact_numbers'] = $numbers;
        }

        $personData += $this->extraPersonData($row);

        /**
         * Bitrix itself has duplicate contact records (same email+phone
         * under two different Bitrix contact ids) — reproduce the same
         * `unique_id` Krayin's repository would compute and check for it
         * first, so those don't crash the row on the DB's unique
         * constraint and instead just reuse the Person already created for
         * the earlier duplicate.
         */
        $uniqueIdParts = array_filter([$ownerId, null, $emails[0]['value'] ?? null]);
        $computedUniqueId = implode('|', $uniqueIdParts);
        if ($numbers) {
            $computedUniqueId .= '|'.$numbers[0]['value'];
        }

        /**
         * A contact with neither email nor phone (or a deal with no contact at
         * all) would get `unique_id` = just the owner id, shared by every such
         * person: the repository's unique index would reject the second one
         * and the lookups below would merge unrelated people into the first.
         * Give them a synthetic id tied to the Bitrix record instead, which is
         * also what makes re-running the import find them again.
         */
        $synthetic = ! $emails && ! $numbers;

        if ($synthetic) {
            $computedUniqueId = $ownerId.'|bitrix:'.($bitrixContactId !== '' ? $bitrixContactId : 'deal:'.$this->col($row, 'ID'));
        }

        if (isset($this->personCache['uid:'.$computedUniqueId])) {
            $existingId = $this->personCache['uid:'.$computedUniqueId];

            if ($bitrixContactId !== '') {
                $this->personCache[$bitrixContactId] = $existingId;
            }

            return $existingId;
        }

        $existingByUniqueId = $this->personRepository->findOneByField('unique_id', $computedUniqueId);

        if ($existingByUniqueId) {
            if ($bitrixContactId !== '') {
                $this->personCache[$bitrixContactId] = $existingByUniqueId->id;
            }
            $this->personCache['uid:'.$computedUniqueId] = $existingByUniqueId->id;

            return $existingByUniqueId->id;
        }

        $person = $this->personRepository->create($personData);

        /**
         * `contact_numbers` is left out of the payload for a phoneless contact
         * (see above), so it is stored as NULL — and the lead's detail page
         * loops over it and answers 500. An empty list is what the UI itself
         * saves for a contact without phones.
         */
        $fix = $numbers ? [] : ['contact_numbers' => '[]'];

        if ($synthetic) {
            // The repository overwrites unique_id on create, so it is set afterwards.
            $fix['unique_id'] = $computedUniqueId;
        }

        if ($fix) {
            $person->newQuery()->where('id', $person->id)->update($fix);
        }

        $this->personCache['uid:'.$computedUniqueId] = $person->id;

        $createdAt = $this->parseDate($this->col($row, 'Contacto: Creado el'), true, 'Contacto: Creado el');
        if ($createdAt) {
            $person->newQuery()->where('id', $person->id)->update(['created_at' => $createdAt]);
        }

        if ($bitrixContactId !== '') {
            $this->personCache[$bitrixContactId] = $person->id;
        }

        return $person->id;
    }

    /**
     * Resolves a select attribute's option label to its id, auto-creating
     * the option (case-insensitive match) when it doesn't exist yet — e.g.
     * "frio" for calificacion_lead, which the seeded Alto/Medio/Bajo
     * options don't cover.
     */
    protected function resolveOption(string $attributeCode, string $label): ?int
    {
        $cacheKey = $attributeCode.'|'.mb_strtolower($label);

        if (isset($this->optionCache[$cacheKey])) {
            return $this->optionCache[$cacheKey];
        }

        $attribute = $this->attributeRepository->findOneWhere(['code' => $attributeCode, 'entity_type' => 'leads']);

        if (! $attribute) {
            return null;
        }

        $option = $attribute->options->first(fn ($o) => mb_strtolower($o->name) === mb_strtolower($label));

        if (! $option && $this->commit) {
            $option = $attribute->options()->create(['name' => $label]);
            $this->line("    + opción nueva \"{$label}\" en {$attributeCode}");
        }

        $id = $option?->id;

        if ($id) {
            $this->optionCache[$cacheKey] = $id;
        }

        return $id;
    }

    protected function parseMoney(string $value): float
    {
        if ($value === '') {
            return 0;
        }

        return (float) preg_replace('/[^\d.\-]/', '', $value);
    }

    /**
     * Formatos aceptados, en orden de intento: el de Bitrix (`d/m/Y[ h:i:s a]`)
     * y el ISO que produce cualquier export o script que no pase por Bitrix
     * directamente (`Y-m-d[ H:i:s]`). Hasta 2026-09-21 un valor en un formato
     * no reconocido se descartaba en silencio (quedaba `null`) — así 35 filas
     * de un import real perdieron `fecha_venta`, `closed_at` y `created_at`
     * porque venían en ISO en vez de `d/m/Y` (ver conciliación 2026-09-21).
     */
    protected const DATE_FORMATS = [
        true => ['d/m/Y h:i:s a', 'Y-m-d H:i:s'],
        false => ['d/m/Y', 'Y-m-d'],
    ];

    /**
     * $column es solo para el mensaje de error — identifica en qué columna
     * del CSV está el valor que no se pudo interpretar, para que el reporte
     * de fila apunte directo al dato malo en vez de obligar a adivinar.
     */
    protected function parseDate(string $value, bool $withTime, string $column = ''): ?string
    {
        if ($value === '') {
            return null;
        }

        foreach (self::DATE_FORMATS[$withTime] as $format) {
            try {
                $date = Carbon::createFromFormat($format, $value);
            } catch (\Throwable) {
                continue;
            }

            if ($date !== false) {
                return $date->format($withTime ? 'Y-m-d H:i:s' : 'Y-m-d');
            }
        }

        throw new \RuntimeException(
            'columna "'.($column ?: '?').'": la fecha "'.$value.'" no coincide con ningún formato reconocido (d/m/Y[ h:i:s a] o Y-m-d[ H:i:s])'
        );
    }

    protected function col(array $row, string $column): string
    {
        $i = $this->columnIndex[$column] ?? null;

        return $i === null ? '' : trim($row[$i] ?? '');
    }
}
