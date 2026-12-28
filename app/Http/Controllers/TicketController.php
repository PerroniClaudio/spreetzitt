<?php

namespace App\Http\Controllers;

use App\Imports\TicketsImport;
use App\Jobs\SendCloseTicketEmail;
use App\Jobs\SendGroupWarningEmail;
use App\Jobs\SendOpenTicketEmail;
use App\Jobs\SendUpdateEmail;
use App\Models\Company;
use App\Models\Domustart\DomustartTicket;
use App\Models\Group;
use App\Models\Hardware;
use App\Models\HardwareAuditLog;
use App\Models\Invoice;
use App\Models\Ticket;
use App\Models\TicketAssignmentHistoryRecord;
use App\Models\TicketCause;
use App\Models\TicketFile;
use App\Models\TicketLog;
use App\Models\TicketMessage;
use App\Models\TicketStage;
use App\Models\TicketStatusUpdate;
use App\Models\TicketType;
use App\Models\User;
use App\Support\TicketReportAccess;
use App\Support\TicketWebformMetadata;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache; // Otherwise no redis connection :)
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Laravel\Pennant\Feature;
use Maatwebsite\Excel\Facades\Excel;

class TicketController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index(Request $request)
    {
        // Show only the tickets belonging to the authenticated user (for company users and company_admin. support admin use adminGroupsTickets)

        $user = $request->user();
        // Deve comprendere i ticket chiusi?
        $withClosed = $request->query('with-closed') == 'true' ? true : false;

        $selectedCompanyId = $this->getSelectedCompanyId($user);
        if (! $selectedCompanyId) {
            return response(['message' => 'No company selected'], 400);
        }

        $closedStageId = TicketStage::where('system_key', 'closed')->value('id');

        // Generazione query in base ai parametri della richiesta.
        $query = Ticket::query()->where('company_id', $selectedCompanyId);
        if (! $withClosed) {
            $query->where('stage_id', '!=', $closedStageId);
        }
        if ($user['is_company_admin'] != 1) {
            $query->where(function (Builder $query) use ($user) {
                /**
                 * @disregard Intelephense non rileva il metodo whereIn
                 */
                $query->where('user_id', $user->id)
                    ->orWhere('referer_id', $user->id);
                if ($user->is_company_admin) {
                    /**
                     * @disregard Intelephense non rileva il metodo whereIn
                     */
                    $query->orWhere('referer_it_id', $user->id);
                }
            });
        }
        $query->with([
            'referer' => function ($query) {
                $query->select('id', 'name', 'surname', 'email');
            },
            'refererIt' => function ($query) {
                $query->select('id', 'name', 'surname', 'email');
            },
            'user' => function ($query) {
                $query->select('id', 'name', 'surname', 'email', 'is_admin');
            },
            'stage' => function ($query) {
                $query->select('id', 'name');
            },
        ]);

        // Generazione chiave cache in base all'utente e ai parametri della richiesta.
        if ($withClosed) {
            $cacheKey = 'user_'.$user->id.'_'.$selectedCompanyId.'_tickets_with_closed';
        } else {
            $cacheKey = 'user_'.$user->id.'_'.$selectedCompanyId.'_tickets';
        }

        // Recupero dati e salvataggio in cache per 5 minuti
        $tickets = Cache::remember($cacheKey, now()->addMinutes(5), function () use ($query) {

            $ticketsTemp = $query->get();

            foreach ($ticketsTemp as $ticket) {
                if ($ticket->user && $ticket->user->is_admin) {
                    $ticket->user->id = 1;
                    $ticket->user->name = 'Supporto';
                    $ticket->user->surname = '';
                    $ticket->user->email = 'Supporto';
                }
            }

            return $ticketsTemp;
        });

        return response([
            'tickets' => $tickets,
        ], 200);
    }

    /**
     * Recupera i ticket di tipo scheduling con i relativi tempi per un ticket specifico.
     */
    public function getSchedulingTicketsWithTimes(Ticket $ticket, Request $request)
    {
        $closedStageId = TicketStage::where('system_key', 'closed')->value('id');

        // Costruisci la query in modo che possa essere modificata esternamente
        $query = Ticket::query()
            ->whereHas('ticketType', function ($q) {
                $q->where('is_scheduling', true);
            });

        // Se il parametro with_open è false o non presente, mostra solo i ticket chiusi
        if (! $request->has('with_open') || $request->query('with_open') === 'false') {
            $query->where('stage_id', $closedStageId);
        }
        // Se il parametro with_approved è true, mostra solo i ticket senza approvazione del tempo
        if ($request->has('with_approved') && $request->query('with_approved') === 'true') {
            $query->where('is_scheduling_time_approved', false);
        }

        $tickets = $query
            ->with(['ticketType:id,name', 'user:id,name,surname', 'stage:id,name'])
            ->withSum('schedulingSlaves as scheduling_slaves_total_time', 'actual_processing_time')
            ->get();

        return response([
            'tickets' => $tickets,
        ], 200);
    }

    /**
     * Approva il tempo di scheduling per un ticket (solo superadmin).
     */
    public function approveSchedulingTime(Ticket $ticket, Request $request)
    {
        $user = $request->user();
        if ($user['is_superadmin'] != 1) {
            return response(['message' => 'Unauthorized'], 401);
        }

        if ($ticket->is_scheduling_time_approved) {
            return response(['ticket' => $ticket, 'message' => 'Scheduling time already approved.'], 200);
        }

        $ticket->is_scheduling_time_approved = 1;
        $ticket->save();

        TicketStatusUpdate::create([
            'ticket_id' => $ticket->id,
            'user_id' => $user->id,
            'content' => 'Tempo di attività programmata approvato.',
            'type' => 'scheduling',
        ]);

        $ticket->invalidateCache();

        return response(['ticket' => $ticket], 200);
    }

    /**
     * Rimuove l'approvazione del tempo di scheduling per un ticket (solo superadmin).
     */
    public function removeApproveSchedulingTime(Ticket $ticket, Request $request)
    {
        $user = $request->user();
        if ($user['is_superadmin'] != 1) {
            return response(['message' => 'Unauthorized'], 401);
        }

        if (! $ticket->is_scheduling_time_approved) {
            return response(['ticket' => $ticket, 'message' => 'Scheduling time approval already removed.'], 200);
        }

        $ticket->is_scheduling_time_approved = 0;
        $ticket->save();

        TicketStatusUpdate::create([
            'ticket_id' => $ticket->id,
            'user_id' => $user->id,
            'content' => 'Approvazione del tempo di attività programmata rimossa.',
            'type' => 'scheduling',
        ]);

        $ticket->invalidateCache();

        return response(['ticket' => $ticket], 200);
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create()
    {
        //

        return response([
            'message' => 'Please use /api/store to create a new ticket',
        ], 404);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {

        $user = $request->user();

        if (is_string($request->input('linked_ticket_closure'))) {
            $request->merge(['linked_ticket_closure' => json_decode($request->input('linked_ticket_closure'), true)]);
        }

        $fields = $request->validate([
            'description' => 'required|string',
            'type_id' => 'required|int',
            'referer_it' => 'required|int',
            'is_open_mail_blocked' => 'sometimes|boolean',
            'parent_ticket_id' => 'nullable|integer|prohibits:reopen_parent_ticket_id',
            'reopen_parent_ticket_id' => 'nullable|integer',
            'linked_ticket_action' => 'sometimes|required|in:leave_open,close',
            'linked_ticket_closure' => 'required_if:linked_ticket_action,close|prohibited_unless:linked_ticket_action,close|array',
        ]);

        $isOpenMailBlocked = (bool) ($fields['is_open_mail_blocked'] ?? false);
        abort_if($isOpenMailBlocked && ! $user->is_superadmin, 403);

        $linkAction = $fields['linked_ticket_action'] ?? null;
        $parentId = $fields['parent_ticket_id'] ?? null;
        $reopenParentId = $fields['reopen_parent_ticket_id'] ?? null;
        abort_if($linkAction !== null && ! $parentId, 422, 'Specificare il ticket di origine.');
        abort_if($parentId && ! $user->is_admin, 403);

        try {
            $ticket = DB::transaction(function () use ($request, $fields, $user, $isOpenMailBlocked, $linkAction, $parentId, $reopenParentId) {
                $newTicketStageId = TicketStage::where('system_key', 'new')->value('id');
                $closedTicketStageId = TicketStage::where('system_key', 'closed')->value('id');
                $ticketType = TicketType::findOrFail($fields['type_id']);
                $groupId = $ticketType->groups->first()?->id;
                $companyId = $request->input('company') && $user->is_admin
                    ? $request->input('company')
                    : $ticketType->company_id;

                // Controllo per attività programmata
                if ($ticketType->is_scheduling == 1) {
                    if (! $user->can_open_scheduling) {
                        abort(403, 'Non si hanno i permessi per aprire un ticket di tipo attività programmata');
                    }
                    if (! $request->scheduledDuration) {
                        abort(400, 'La durata pianificata è obbligatoria per questo tipo di ticket');
                    }
                }

                // Controlli per operazione strutturata
                $slaveTicketsRequest = collect();
                if ($ticketType->is_master == 1) {

                    $slaveTypes = $ticketType->slaveTypes();

                    $decodedSlaveTickets = $request->slaveTickets ? json_decode($request->slaveTickets, true) : [];
                    $slaveTicketsRequest = collect($decodedSlaveTickets);

                    if (
                        ! isset($request->slaveTickets) ||
                        ($slaveTypes->wherePivot('is_required', 1)->pluck('ticket_types.id')->diff($slaveTicketsRequest->pluck('type_id'))->count() > 0)
                    ) {
                        abort(400, 'Dati mancanti o incompleti per i ticket collegati. '
                            .$slaveTypes->wherePivot('is_required', 1)->pluck('id')->diff($slaveTicketsRequest->pluck('type_id'))->count()
                            .' di '.$slaveTypes->wherePivot('is_required', 1)->count());
                    }
                }

                // Controlli per progetto
                if ($ticketType->is_project == 1) {
                    if (! $user->can_open_project) {
                        abort(403, 'Non si hanno i permessi per aprire un ticket di tipo progetto');
                    }
                    if (! $request->projectExpectedDuration || ! $request->projectName || ! $request->projectStartDate || ! $request->projectEndDate) {
                        abort(400, 'Nome e durata pianificata sono obbligatori per questo tipo di ticket');
                    }
                }

                // Admin o con ticketType.company_id tra le sue aziende
                $selectedCompanyId = $this->getSelectedCompanyId($user);
                if (! $user->is_admin && (! $selectedCompanyId || $selectedCompanyId != $ticketType->company_id)) {
                    abort(401, 'Unauthorized');
                }

                $parent = null;
                $closure = null;
                $replacement = false;
                if ($parentId) {
                    if ($linkAction !== null) {
                        Company::lockForUpdate()->findOrFail($companyId);
                    }
                    $parent = Ticket::lockForUpdate()->findOrFail($parentId);
                    abort_unless($this->canViewTicket($user, $parent), 403);
                    abort_if($linkAction !== null && (int) $companyId !== (int) $parent->company_id, 422, 'I ticket devono appartenere alla stessa azienda.');
                    abort_if($linkAction !== 'leave_open' && $parent->stage_id == $closedTicketStageId, 409, 'Il ticket di origine è già chiuso.');

                    if ($linkAction === 'close') {
                        $closure = $this->validateClosure($parent, $fields['linked_ticket_closure'], $closedTicketStageId, $user, withLinkedTicket: true);
                    }

                    $replacement = $linkAction === null || (bool) ($closure['isRejected'] ?? false);
                    abort_if($replacement && $parent->replacementTickets()->lockForUpdate()->first(['id']), 409, 'Il ticket di origine ha già un sostitutivo.');
                }

                $reopenParent = null;
                if ($reopenParentId) {
                    $reopenParent = Ticket::lockForUpdate()->findOrFail($reopenParentId);
                    abort_unless($this->canViewTicket($user, $reopenParent), 403);
                    abort_unless($this->canReopenTicket($reopenParent, $closedTicketStageId, lock: true), 409, 'Il ticket non può essere riaperto.');
                }

                $ticket = Ticket::create([
                    'description' => $fields['description'],
                    'type_id' => $fields['type_id'],
                    'group_id' => $groupId,
                    'user_id' => $user->id,
                    'status' => '0', // per il momento lo lasciamo perchè non ha un valore di default. Poi questo campo verrà eliminato.
                    'stage_id' => $newTicketStageId,
                    'company_id' => $companyId,
                    'parent_ticket_id' => $parent?->id,
                    'parent_link_type' => $linkAction === null ? null : ($replacement ? Ticket::PARENT_REPLACEMENT : Ticket::PARENT_RELATED),
                    'reopen_parent_id' => $reopenParent?->id,
                    'file' => null,
                    'duration' => 0,
                    'sla_take' => $ticketType['default_sla_take'],
                    'sla_solve' => $ticketType['default_sla_solve'],
                    'priority' => $ticketType['default_priority'],
                    'unread_mess_for_adm' => $user['is_admin'] == 1 ? 0 : 1,
                    'unread_mess_for_usr' => $user['is_admin'] == 1 ? 1 : 0,
                    'source' => $user['is_admin'] == 1 ? ($request->source ?? null) : 'platform',
                    'is_billable' => $ticketType['expected_is_billable'],
                    'referer_it_id' => $request->referer_it ?? null,
                    'referer_id' => $request->referer ?? null,
                    'is_open_mail_blocked' => $isOpenMailBlocked,
                    'scheduled_duration' => $request->scheduledDuration ?? null,
                    'project_expected_duration' => $request->projectExpectedDuration ?? null,
                    'project_name' => $request->projectName ?? null,
                    'project_start' => $request->projectStartDate ?? null,
                    'project_end' => $request->projectEndDate ?? null,
                ]);

                if (Feature::for(config('app.tenant'))->active('ticket.show_visibility_fields')) {
                    $domustartTicket = DomustartTicket::firstOrNew(['id' => $ticket->id]);
                    $domustartTicket->is_visible_all_users = $request->is_visible_all_users ? 1 : 0;
                    $domustartTicket->is_visible_admin = $request->is_visible_admin ? 1 : 0;
                    $domustartTicket->save();
                }

                if ($parent) {
                    $this->logParentLinkChange($parent, $ticket, $user, TicketLog::PARENT_LINK_ADDED);
                }

                if ($parent && $linkAction === null) {
                    $parentOldStageId = $parent->stage_id;
                    $parent->update([
                        'stage_id' => $closedTicketStageId,
                        'is_rejected' => true,
                        'is_form_correct' => false,
                    ]);

                    TicketStatusUpdate::create([
                        'ticket_id' => $parent->id,
                        'user_id' => $user->id,
                        'old_stage_id' => $parentOldStageId,
                        'new_stage_id' => $closedTicketStageId,
                        'content' => 'Ticket chiuso automaticamente in quanto è stato aperto un nuovo ticket collegato: '.$ticket->id,
                        'type' => 'closing',
                    ]);

                    TicketStatusUpdate::create([
                        'ticket_id' => $ticket->id,
                        'user_id' => $user->id,
                        'content' => 'Questo ticket è stato aperto come continuazione del ticket: '.$parent->id,
                        'type' => 'note',
                    ]);
                } elseif ($closure !== null) {
                    $ticketNumber = '#'.$ticket->id;
                    $message = str_replace('{{nuovo_ticket}}', $ticketNumber, $closure['message'], $replacements);
                    $closure['message'] = $replacements > 0
                        ? $message
                        : rtrim($message)."\n\nTicket collegato: ".$ticketNumber;

                    $this->applyClosure($parent, $closure, $closedTicketStageId, $user);
                }

                if ($reopenParent) {
                    TicketStatusUpdate::create([
                        'ticket_id' => $ticket->id,
                        'user_id' => $user->id,
                        'content' => 'Questo ticket è stato aperto come riapertura del ticket: '.$reopenParent->id,
                        'type' => 'note',
                    ]);
                }

                if ($request->file('file') != null) {
                    $file = $request->file('file');
                    $file_name = time().'_'.$file->getClientOriginalName();
                    $storeFile = FileUploadController::storeFile($file, FileUploadController::storagePathPrefix().$ticket->id.'/', $file_name);
                    $ticket->update([
                        'file' => $file_name,
                    ]);
                }

                $hardwareFields = $ticketType->typeHardwareFormField();

                TicketMessage::create([
                    'ticket_id' => $ticket->id,
                    'user_id' => $user->id,
                    'message' => json_encode($request['messageData']),
                    'webform_metadata' => TicketWebformMetadata::fromMessageData($request['messageData'], $hardwareFields->pluck('field_label')),
                    // 'is_read' => 1
                ]);

                TicketMessage::create([
                    'ticket_id' => $ticket->id,
                    'user_id' => $user->id,
                    'message' => $fields['description'],
                    // 'is_read' => 0
                ]);

                // Associazioni ticket-hardware
                $addedHardware = [];
                foreach ($hardwareFields as $field) {
                    if (isset($request['messageData'][$field->field_label])) {
                        $hardwareIds = $request['messageData'][$field->field_label];
                        foreach ($hardwareIds as $id) {
                            $hardware = Hardware::find($id);
                            if (! $hardware) {
                                throw new \Exception('Hardware con id '.$id.' non trovato.');
                            }
                            $ticket->hardware()->syncWithoutDetaching($id);
                            if (! in_array($id, $addedHardware)) {
                                $addedHardware[] = $id;
                            }
                        }
                    }
                }
                HardwareAuditLog::create([
                    'modified_by' => $user->id,
                    'log_subject' => 'hardware_ticket',
                    'log_type' => 'create',
                    'new_data' => json_encode([
                        'ticket_id' => $ticket->id,
                        'hardware_ids' => $addedHardware,
                    ]),
                ]);

                $additionalInformationsForSlaveTickets = array_filter([
                    'office' => $request['messageData']['office'] ?? null,
                    'referer' => $request['referer'] ?? null,
                    'referer_it' => $request['referer_it'] ?? null,
                ], function ($value) {
                    return $value !== null;
                });

                foreach ($slaveTicketsRequest as $slaveTicketToStore) {
                    $this->storeSlaveTickets($slaveTicketToStore, $ticket, $additionalInformationsForSlaveTickets);
                }

                DB::afterCommit(function () use ($ticket, $user, $parent, $reopenParent) {
                    rescue(fn () => $parent?->invalidateCache());
                    rescue(fn () => $reopenParent?->invalidateCache());
                    rescue(fn () => $this->clearUserCache($user));
                    rescue(fn () => dispatch(new SendOpenTicketEmail($ticket, $ticket->brandUrl())));
                });

                return $ticket;
            });
        } catch (ValidationException | HttpExceptionInterface | ModelNotFoundException $e) {
            throw $e;
        } catch (\Exception $e) {
            report($e);

            return response(['message' => 'Errore durante la creazione del ticket.'], 500);
        }

        return response(['ticket' => $ticket], 201);
    }

    public function previewExistingChild(Ticket $ticket, Ticket $child, Request $request)
    {
        $user = $this->linkedTicketManager($ticket, $request);
        $this->validateExistingChildLink($ticket, $child, $user);
        abort_if($child->parent_ticket_id === $ticket->id, 409, 'Il ticket è già collegato.');

        $child->load('ticketType.category');

        return response()->json(['ticket' => [
            'id' => $child->id,
            'category' => $child->ticketType?->category?->name,
            'type' => $child->ticketType?->name,
            'description' => $child->description,
        ]]);
    }

    public function linkExistingChild(Ticket $ticket, Request $request)
    {
        $user = $this->linkedTicketManager($ticket, $request);
        $fields = $request->validate(['child_id' => 'required|integer|min:1']);

        DB::transaction(function () use ($ticket, $fields, $user) {
            // Le modifiche tra ticket esistenti della stessa azienda sono serializzate per evitare cicli concorrenti.
            Company::lockForUpdate()->findOrFail($ticket->company_id);
            $parent = Ticket::lockForUpdate()->findOrFail($ticket->id);
            $child = Ticket::lockForUpdate()->findOrFail($fields['child_id']);
            $this->validateExistingChildLink($parent, $child, $user, lock: true);

            if ($child->parent_ticket_id === $parent->id) {
                return;
            }

            $child->update([
                'parent_ticket_id' => $parent->id,
                'parent_link_type' => Ticket::PARENT_RELATED,
            ]);

            $this->logParentLinkChange($parent, $child, $user, TicketLog::PARENT_LINK_ADDED);
            $this->invalidateLinkedTicketsAfterCommit($parent, $child);
        }, attempts: 3);

        return response()->noContent();
    }

    public function unlinkExistingChild(Ticket $ticket, Ticket $child, Request $request)
    {
        $user = $this->linkedTicketManager($ticket, $request);

        DB::transaction(function () use ($ticket, $child, $user) {
            Company::lockForUpdate()->findOrFail($ticket->company_id);
            $parent = Ticket::lockForUpdate()->findOrFail($ticket->id);
            $child = Ticket::lockForUpdate()->findOrFail($child->id);
            abort_unless($this->canViewTicket($user, $parent) && $this->canViewTicket($user, $child), 403);
            abort_unless($child->parent_ticket_id === $parent->id, 404, 'Collegamento non trovato.');
            abort_unless($child->parent_link_type === Ticket::PARENT_RELATED, 409, 'Il collegamento con un ticket sostitutivo non può essere rimosso.');

            $child->update([
                'parent_ticket_id' => null,
                'parent_link_type' => null,
            ]);

            $this->logParentLinkChange($parent, $child, $user, TicketLog::PARENT_LINK_REMOVED);
            $this->invalidateLinkedTicketsAfterCommit($parent, $child);
        }, attempts: 3);

        return response()->noContent();
    }

    private function linkedTicketManager(Ticket $ticket, Request $request): User
    {
        $user = $request->user();
        abort_unless($user->is_admin && $this->canViewTicket($user, $ticket), 403);

        return $user;
    }

    private function validateExistingChildLink(Ticket $parent, Ticket $child, User $user, bool $lock = false): void
    {
        abort_unless($this->canViewTicket($user, $parent) && $this->canViewTicket($user, $child), 403);
        abort_if($parent->id === $child->id, 422, 'Un ticket non può essere collegato a se stesso.');
        abort_if($parent->company_id !== $child->company_id, 422, 'I ticket devono appartenere alla stessa azienda.');

        if ($child->parent_ticket_id === $parent->id) {
            return;
        }
        abort_if($child->parent_ticket_id !== null, 409, 'Il ticket ha già un ticket di origine.');

        $visited = [$child->id => true];
        $ancestor = $parent;
        while ($ancestor) {
            abort_if(isset($visited[$ancestor->id]), 409, 'Il collegamento creerebbe un ciclo.');
            $visited[$ancestor->id] = true;
            $ancestor = $ancestor->parent_ticket_id
                ? Ticket::query()->when($lock, fn ($query) => $query->lockForUpdate())
                    ->find($ancestor->parent_ticket_id, ['id', 'parent_ticket_id'])
                : null;
        }
    }

    private function logParentLinkChange(Ticket $parent, Ticket $child, User $user, string $type): void
    {
        $content = $type === TicketLog::PARENT_LINK_REMOVED
            ? "Ticket #{$child->id} scollegato dal ticket di origine #{$parent->id}."
            : "Ticket #{$child->id} collegato al ticket di origine #{$parent->id}.";

        $log = TicketLog::create([
            'user_id' => $user->id,
            'content' => $content,
            'type' => $type,
            'show_to_user' => false,
        ]);
        $log->tickets()->attach([$parent->id, $child->id]);
    }

    private function invalidateLinkedTicketsAfterCommit(Ticket $parent, Ticket $child): void
    {
        DB::afterCommit(function () use ($parent, $child) {
            rescue(fn () => $parent->invalidateCache());
            rescue(fn () => $child->invalidateCache());
        });
    }

    private function storeSlaveTickets($slaveTicketToStore, $masterTicket, $additionalInformationsForSlaveTickets)
    {
        try {
            $user = $masterTicket->user;
            $newTicketStageId = TicketStage::where('system_key', 'new')->value('id');

            $ticketType = TicketType::find($slaveTicketToStore['type_id']);
            $group = $ticketType->groups->first();
            $groupId = $group ? $group->id : null;

            if (! $ticketType) {
                throw new \Exception('Tipo di ticket non trovato.'.$slaveTicketToStore['type_id']);
            }
            if ($masterTicket->company_id != $ticketType->company_id) {
                throw new \Exception('Il tipo di ticket non appartiene alla stessa compagnia del ticket master. Master: '.$masterTicket->company_id.' - Collegato: '.$ticketType->company_id);
            }
            if ($ticketType->is_master == 1) {
                throw new \Exception('Non si può collegare un\'operazione strutturata a un\'altra. Tipo: '.$ticketType->name);
            }
            if ($ticketType->is_scheduling == 1) {
                throw new \Exception('Non si può collegare un\'attività pianificata a un\'operazione strutturata. Tipo: '.$ticketType->name);
            }

            $newSlaveTicket = Ticket::create([
                'description' => $slaveTicketToStore['description'],
                'type_id' => $slaveTicketToStore['type_id'],
                'group_id' => $groupId,
                'user_id' => $masterTicket->user_id,
                'status' => '0', // per il momento lo lasciamo perchè non ha un valore di default. Poi questo campo verrà eliminato.
                'stage_id' => $newTicketStageId,
                'company_id' => $masterTicket->company_id ?? $ticketType->company_id,
                'file' => null,
                'duration' => 0,
                'sla_take' => $ticketType['default_sla_take'],
                'sla_solve' => $ticketType['default_sla_solve'],
                'priority' => $ticketType['default_priority'],
                'unread_mess_for_adm' => $user['is_admin'] == 1 ? 0 : 1,
                'unread_mess_for_usr' => $user['is_admin'] == 1 ? 1 : 0,
                'source' => $user['is_admin'] == 1 ? ($masterTicket->source ?? null) : 'platform',
                'is_billable' => $ticketType['expected_is_billable'],
                'referer_it_id' => $masterTicket->referer_it_id ?? null,
                'referer_id' => $masterTicket->referer_id ?? null,
                'master_id' => $masterTicket->id,
            ]);

            if (Feature::for(config('app.tenant'))->active('ticket.show_visibility_fields')) {
                $domustartTicket = DomustartTicket::firstOrNew(['id' => $newSlaveTicket->id]);
                $domustartTicket->is_visible_all_users = $masterTicket->is_visible_all_users ? 1 : 0;
                $domustartTicket->is_visible_admin = $masterTicket->is_visible_admin ? 1 : 0;
                $domustartTicket->save();
            }

            // Al momento il parent ticket si prende dal master ticket se serve. (non si riporta nello slave)
            // if ($request->parent_ticket_id) {
            //     $parentTicket = Ticket::find($request->parent_ticket_id);
            //     if ($parentTicket) {
            //         // Se il padre ha già un figlio non può averne un altro.
            //         if (Ticket::where('parent_ticket_id', $parentTicket->id)->exists()) {
            //             return response([
            //                 'message' => 'Il ticket padre ha già un figlio. Impossibile associarne altri.',
            //             ], 400);
            //         }

            //         $ticket->parent_ticket_id = $parentTicket->id;
            //         $ticket->save();

            //         // Salva lo stato del ticket prima di modificarlo
            //         $parentOldStageId = $parentTicket->stage_id;

            //         // Chiude il ticket padre, segnala che il ticket procede in quello nuovo
            //         $parentTicket->stage_id = $closedTicketStageId;
            //         $parentTicket->is_rejected = 1;
            //         $parentTicket->is_form_correct = 0;

            //         $parentTicket->save();

            //         TicketStatusUpdate::create([
            //             'ticket_id' => $parentTicket->id,
            //             'user_id' => $user->id,
            //             'old_stage_id' => $parentOldStageId,
            //             'new_stage_id' => $closedTicketStageId,
            //             'content' => 'Ticket chiuso automaticamente in quanto è stato aperto un nuovo ticket collegato: '.$ticket->id,
            //             'type' => 'closing',
            //         ]);

            //         TicketStatusUpdate::create([
            //             'ticket_id' => $ticket->id,
            //             'user_id' => $user->id,
            //             'content' => 'Questo ticket è stato aperto come continuazione del ticket: '.$parentTicket->id,
            //             'type' => 'note',
            //         ]);

            //         // Invalida la cache per chi ha creato il ticket e per i referenti.

            //         $parentTicket->invalidateCache();
            //     }
            // }

            // Se è una riapertura si vede dal master ticket. non si riporta nello slave.
            // Richiesta di riapertura ticket. Tutti possono riaprire un ticket, entro 7 giorni dalla chiusura.
            // if ($request->reopen_parent_ticket_id) {
            //     $reopenedTicket = Ticket::find($request->reopen_parent_ticket_id);
            //     if ($reopenedTicket) {
            //         if ($reopenedTicket->stage_id != $closedTicketStageId) {
            //             return response([
            //                 'message' => 'Il ticket non è chiuso. Impossibile riaprirlo.',
            //             ], 400);
            //         }
            //         // Se il ticket con l'id da inserire in reopen_parent_id è già stato riaperto, non può essere riaperto di nuovo (si dovrebbe riaprire quello successivo).
            //         $existingChildTicket = Ticket::where('reopen_parent_id', $reopenedTicket->id)->first();
            //         if ($existingChildTicket) {
            //             return response([
            //                 'message' => 'Il ticket è già stato riaperto. Impossibile riaprirlo nuovamente. Provare col ticket '.$existingChildTicket->id,
            //             ], 400);
            //         }

            //         // Se il ticket è stato chiuso e sono passati più di 7 giorni dalla chiusura, non può essere riaperto.
            //         $can_reopen = false;
            //         $closingUpdate = $reopenedTicket->statusUpdates()
            //             ->where('type', 'closing')
            //             ->orderBy('created_at', 'desc')
            //             ->first();
            //         if ($closingUpdate) {
            //             $can_reopen = (time() - strtotime($closingUpdate->created_at)) < (7 * 24 * 60 * 60);
            //         }
            //         if (! $can_reopen) {
            //             return response([
            //                 'message' => 'Il ticket è stato chiuso da più di 7 giorni. Impossibile riaprirlo.',
            //             ], 400);
            //         }

            //         $ticket->reopen_parent_id = $reopenedTicket->id;
            //         $ticket->save();

            //         TicketStatusUpdate::create([
            //             'ticket_id' => $ticket->id,
            //             'user_id' => $user->id,
            //             'content' => 'Questo ticket è stato aperto come riapertura del ticket: '.$reopenedTicket->id,
            //             'type' => 'note',
            //         ]);

            //         // Invalida la cache per chi ha creato il ticket e per i referenti.
            //         // Anche se non ci sono modifiche al modello la invalidiamo perchè nella risposta potremmo inserire dati sulla riapertura.
            //         $reopenedTicket->invalidateCache();
            //     }
            // }

            // if ($request->file('file') != null) {
            //     $file = $request->file('file');
            //     $file_name = time().'_'.$file->getClientOriginalName();
            //     $storeFile = FileUploadController::storeFile($file, 'tickets/'.$ticket->id.'/', $file_name);
            //     $ticket->update([
            //         'file' => $file_name,
            //     ]);
            // }

            $slaveTicketToStore['messageData'] = array_merge($slaveTicketToStore['messageData'], $additionalInformationsForSlaveTickets);
            $hardwareFields = $ticketType->typeHardwareFormField();

            TicketMessage::create([
                'ticket_id' => $newSlaveTicket->id,
                'user_id' => $user->id,
                'message' => json_encode($slaveTicketToStore['messageData']),
                'webform_metadata' => TicketWebformMetadata::fromMessageData($slaveTicketToStore['messageData'], $hardwareFields->pluck('field_label')),
                // 'is_read' => 1
            ]);

            TicketMessage::create([
                'ticket_id' => $newSlaveTicket->id,
                'user_id' => $user->id,
                'message' => $slaveTicketToStore['description'],
                // 'is_read' => 0
            ]);

            // Associazioni ticket-hardware
            $addedHardware = [];
            foreach ($hardwareFields as $field) {
                if (isset($slaveTicketToStore['messageData'][$field->field_label])) {
                    $hardwareIds = $slaveTicketToStore['messageData'][$field->field_label];
                    foreach ($hardwareIds as $id) {
                        $hardware = Hardware::find($id);
                        if (! $hardware) {
                            throw new \Exception('Hardware con id '.$id.' non trovato.');
                        }
                        $newSlaveTicket->hardware()->syncWithoutDetaching($id);
                        if (! in_array($id, $addedHardware)) {
                            $addedHardware[] = $id;
                        }
                    }
                }
            }
            HardwareAuditLog::create([
                'modified_by' => $user->id,
                'log_subject' => 'hardware_ticket',
                'log_type' => 'create',
                'new_data' => json_encode([
                    'ticket_id' => $newSlaveTicket->id,
                    'hardware_ids' => $addedHardware,
                ]),
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            throw new \Exception('Dati mancanti o non validi per i ticket collegati. '.$e->getMessage());
        }

    }

    /**
     * Store newly created resources in storage, starting from a file.
     */
    public function storeMassive(Request $request)
    {
        $request->validate([
            'data' => 'required|string',
            'file' => 'required|file|mimes:xlsx,csv',
        ]);

        $user = $request->user();

        if ($user['is_admin'] != 1) {
            return response([
                'message' => 'The user must be an admin.',
            ], 401);
        }

        $data = json_decode($request->data);

        $additionalData = []; // I tuoi dati aggiuntivi

        $additionalData['user'] = $user;
        $additionalData['formData'] = $data;

        try {
            Excel::import(new TicketsImport($additionalData), $request->file('file'));

            return response()->json(['success' => true, 'message' => 'Importazione completata con successo.']);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => 'Errore durante l\'importazione.\\n\\n'.$e->getMessage()], 500);
        }
    }

    /**
     * Display the specified resource.
     */
    public function show($id, Request $request)
    {
        $user = $request->user();

        $ticket = Ticket::where('id', $id)->with([
            'ticketType' => function ($query) {
                $query->with('category');
            },
            'hardware' => function ($query) {
                $query->with('hardwareType');
            },
            'company' => function ($query) {
                $query->select('id', 'name', 'logo_url', 'data_owner_email');
            },
            'user' => function ($query) {
                $query->select('id', 'name', 'surname', 'email', 'is_admin');
            },
            'stage' => function ($query) {
                $query->select('id', 'name', 'description', 'admin_color', 'user_color', 'is_sla_pause', 'system_key');
            },
            'contract' => function ($query) {
                $query->select('id', 'name');
            },
            'invoice' => function ($query) {
                $query->select('id', 'number', 'invoice_date', 'payment_stage_id');
            },
            'files' => function ($query) use ($user) {
                if (! $user->is_admin) {
                    $query->where('is_deleted', false);
                }
            },
        ])->first();

        if ($ticket == null) {
            return response([
                'message' => 'Ticket not found',
            ], 404);
        }

        // 2. Controlla autorizzazione
        if (! $this->canViewTicket($user, $ticket)) {
            return response(['message' => 'Unauthorized'], 401);
        }

        // 3. Applica trasformazioni per il frontend
        $this->maskSupportUserIfNeeded($user, $ticket);
        $this->markMessagesAsRead($user, $ticket);
        $this->addVirtualFields($ticket, $user);
        $ticket->company?->makeHidden('data_owner_email');

        // Aggiungere alla fine i dati che servono solo nella risposta e non vanno salvati nel DB
        if ($ticket->ticketType->is_master == 1) {
            // Usa setAttribute invece di assegnazione diretta per evitare che venga considerato "dirty"
            $ticket->setAttribute('slavesActualProcessingTimesSum', $ticket->slaves()->sum('actual_processing_time') ?? 0);
        }

        if ($ticket->ticketType->is_project == 1) {
            $ticket->setAttribute('projectSlavesActualProcessingTimesSum', $ticket->projectTickets()->sum('actual_processing_time') ?? 0);
        }

        return response([
            'ticket' => $ticket,
            'from' => time(),
        ], 200);
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(Ticket $ticket)
    {

        return response([
            'message' => 'Please use /api/update to update an existing ticket',
        ], 404);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, Ticket $ticket)
    {
        //

        $user = $request->user();
        // Ricrea la stringa della cacheKey per invalidarla, visto che c'è stata una modifica.
        $cacheKey = 'user_'.$user->id.'_tickets_show:'.$ticket->id;

        $fields = $request->validate([
            'duration' => 'required|string',
            'due_date' => 'required|date',
        ]);

        $ticket = Ticket::where('id', $ticket->id)->where('user_id', $user->id)->first();

        $ticket->update([
            'duration' => $fields['duration'],
            'due_date' => $fields['due_date'],
        ]);

        cache()->forget($cacheKey);

        return response([
            'ticket' => $ticket,
        ], 200);
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Ticket $ticket, Request $request)
    {
        //
        $user = $request->user();

        $closedTicketStageId = TicketStage::where('system_key', 'closed')->value('id');

        $ticket = Ticket::where('id', $ticket->id)->where('user_id', $user->id)->first();
        cache()->forget('user_'.$user->id.'_tickets');
        cache()->forget('user_'.$user->id.'_tickets_with_closed');

        $ticket->update([
            'stage_id' => $closedTicketStageId,
        ]);
    }

    public function updateStatus(Ticket $ticket, Request $request)
    {
        $newTicketStageId = TicketStage::where('system_key', 'new')->value('id');
        $closedTicketStageId = TicketStage::where('system_key', 'closed')->value('id');

        // Controlla se lo status è presente nella richiesta e se è tra quelli validi.
        $request->validate([
            'stage_id' => 'required|int|exists:ticket_stages,id,deleted_at,NULL',
        ]);
        $isAdminRequest = $request->user()['is_admin'] == 1;

        if (! $isAdminRequest) {
            return response([
                'message' => 'The user must be an admin.',
            ], 401);
        }

        // Se lo status della richiesta è uguale a quello attuale, non fa nulla.
        if ($ticket->stage_id == $request->stage_id) {
            return response([
                'message' => 'The ticket is already in this status.',
            ], 200);
        }

        // Se lo status corrisponde a "Chiuso", non permette la modifica.
        // si può chiudere solo usando l'apposita funzione di chiusura, che fa i controlli e richiede le informazioni necessarie.
        // $index_status_chiuso = array_search('Chiuso', $ticketStages); // dovrebbe essere 5
        // if ($request->status == $index_status_chiuso) {
        if ($request->stage_id == $closedTicketStageId) {
            return response([
                'message' => 'It\'s not possible to close the ticket from here',
            ], 400);
        }

        // Se il ticket è chiuso, lo stato non può essere modificato.
        // if ($ticket->status == $index_status_chiuso) {
        if ($ticket->stage_id == $closedTicketStageId) {
            return response([
                'message' => 'The ticket is already closed. It cannot be modified.',
            ], 400);
        }

        $oldStageId = $ticket->stage_id;

        $ticket->fill([
            'stage_id' => $request->stage_id,
            'wait_end' => $request['wait_end'],
        ])->save();

        $newTicketStageText = TicketStage::find($request->stage_id)->name;

        $update = TicketStatusUpdate::create([
            'ticket_id' => $ticket->id,
            'user_id' => $request->user()->id,
            'old_stage_id' => $oldStageId,
            'new_stage_id' => $request->stage_id,
            // 'content' => 'Stato del ticket modificato in "'.$ticketStages[$request->status].'"',
            'content' => 'Stato del ticket modificato in "'.$newTicketStageText.'"',
            'type' => 'status',
        ]);

        dispatch(new SendUpdateEmail($update));

        if ($ticket->stage_id != $newTicketStageId && ! $ticket->handler) {
            // Se il ticket viene spostato in uno stato diverso da "Nuovo" e non ha un gestore, lo assegna all'utente che ha fatto la modifica, se è nel gruppo. Altrimenti al primo del gruppo.
            $selectedGroup = null;
            $adminUser = null;

            if ($ticket->group && $ticket->group->users->count() > 0) {
                // Se il ticket ha già un gruppo associato e quel gruppo ha utenti, usa quello
                $selectedGroup = $ticket->group;
                // Se l'utente che fa la richiesta è nel gruppo, usa quello, altrimenti prendi il primo
                $adminUser = $selectedGroup->users->where('id', $request->user()->id)->first()
                    ?? $selectedGroup->users->first();
            }

            if ($adminUser) {
                $ticket->admin_user_id = $adminUser->id;
                $ticket->save();

                $assignUpdate = TicketStatusUpdate::create([
                    'ticket_id' => $ticket->id,
                    'user_id' => $adminUser->id, // Anche se non l'ha richiesto lui, ma è obbligatorio questo campo e deve essere un utente esistente
                    'content' => "Modifica automatica: Ticket assegnato all'utente ".$adminUser->name.' '.($adminUser->surname ?? ''),
                    'type' => 'assign',
                ]);

                dispatch(new SendUpdateEmail($assignUpdate, true));
                // Invia mail di avviso a tutto il gruppo che un ticket è stato assegnato automaticamente e non è detto che venga gestito da quell'utente.
                dispatch(new SendGroupWarningEmail('auto-assign', $selectedGroup, $ticket, $assignUpdate));
            }
        }

        // Invalida la cache per chi ha creato il ticket e per i referenti.
        $ticket->invalidateCache();

        return response([
            'ticket' => $ticket,
        ], 200);
    }

    public function addNote(Ticket $ticket, Request $request)
    {
        $fields = $request->validate([
            'message' => 'required|string',
        ]);

        $update = TicketStatusUpdate::create([
            'ticket_id' => $ticket->id,
            'user_id' => $request->user()->id,
            'content' => $request->message,
            'type' => 'note',
        ]);

        dispatch(new SendUpdateEmail($update));

        return response([
            'new-note' => $request->message,
        ], 200);
    }

    public function updateTicketPriority(Ticket $ticket, Request $request)
    {
        $fields = $request->validate([
            'priority' => 'required|string',
        ]);

        if ($request->user()['is_admin'] != 1) {
            return response([
                'message' => 'The user must be an admin.',
            ], 401);
        }

        $priorities = ['low', 'medium', 'high', 'critical']; // Define the priorities array

        if (! in_array($fields['priority'], $priorities)) {
            return response([
                'message' => 'Invalid priority value.',
            ], 400);
        }

        $company = $ticket->company;
        $sla_take_key = 'sla_take_'.$fields['priority'];
        $sla_solve_key = 'sla_solve_'.$fields['priority'];
        $new_sla_take = $company[$sla_take_key];
        $new_sla_solve = $company[$sla_solve_key];

        if ($new_sla_take == null || $new_sla_solve == null) {
            return response([
                'message' => 'Company sla for '.$fields['priority'].' priority must be set.',
            ], 400);
        }

        $old_priority = (isset($ticket['priority']) && strlen($ticket['priority']) > 0) ? $ticket['priority'] : 'not set';

        $ticket->update([
            'priority' => $fields['priority'],
            'sla_take' => $new_sla_take,
            'sla_solve' => $new_sla_solve,
        ]);

        $update = TicketStatusUpdate::create([
            'ticket_id' => $ticket->id,
            'user_id' => $request->user()->id,
            'content' => 'Priorità del ticket modificata da '.$old_priority.' a '.$fields['priority'].'. SLA aggiornata di conseguenza.',
            'type' => 'sla',
        ]);

        dispatch(new SendUpdateEmail($update));

        return response([
            'ticket' => $ticket,
        ], 200);
    }

    public function updateTicketIsBillable(Ticket $ticket, Request $request)
    {
        $fields = $request->validate([
            'is_billable' => 'required|boolean',
        ]);

        if ($request->user()['is_admin'] != 1) {
            return response([
                'message' => 'The user must be an admin.',
            ], 401);
        }

        // Verifica se il campo 'is_billable' è stato modificato
        $ticket->is_billable = $fields['is_billable'];
        $isValueChanged = $ticket->isDirty('is_billable');

        if (! $isValueChanged) {
            return response([
                'message' => 'Nessuna modifica apportata alla fatturabilità del ticket.',
            ], 400);
        }

        if ($ticket->is_billing_validated == 1) {
            // Se la fatturabilità è già stata validata, non può essere modificata.
            return response([
                'message' => 'La fatturabilità del ticket è già stata validata. Non può essere modificata.',
            ], 400);
        }

        $ticket->save();

        // Refresh del ticket per assicurarsi che i cast siano applicati
        $ticket->refresh();

        $update = TicketStatusUpdate::create([
            'ticket_id' => $ticket->id,
            'user_id' => $request->user()->id,
            'content' => 'Ticket impostato come: '.($fields['is_billable'] ? 'Fatturabile' : 'Non fatturabile'),
            'type' => 'billing',
        ]);

        dispatch(new SendUpdateEmail($update));

        return response([
            'ticket' => $ticket,
        ], 200);
    }

    public function updateTicketBillableValueCause(Ticket $ticket, Request $request)
    {
        $fields = $request->validate([
            'billable_value_cause_id' => 'nullable|exists:billable_value_causes,id',
        ]);

        if ($request->user()['is_admin'] != 1) {
            return response([
                'message' => 'The user must be an admin.',
            ], 401);
        }

        // Verifica se il campo è stato modificato
        $ticket->billable_value_cause_id = $fields['billable_value_cause_id'];
        $isValueChanged = $ticket->isDirty('billable_value_cause_id');

        if (! $isValueChanged) {
            return response([
                'message' => 'Nessuna modifica apportata alla causa di fatturabilità del ticket.',
            ], 400);
        }

        $ticket->save();

        // Refresh del ticket per assicurarsi che i cast siano applicati
        $ticket->refresh();

        $causeText = 'Non definita';
        if ($fields['billable_value_cause_id']) {
            $billableValueCause = \App\Models\BillableValueCause::find($fields['billable_value_cause_id']);
            $causeText = $billableValueCause ? $billableValueCause->name : 'Non definita';
        }

        $update = TicketStatusUpdate::create([
            'ticket_id' => $ticket->id,
            'user_id' => $request->user()->id,
            'content' => 'Causa di fatturabilità del ticket impostata su: '.$causeText,
            'type' => 'billing',
        ]);

        dispatch(new SendUpdateEmail($update));

        return response([
            'ticket' => $ticket,
        ], 200);
    }

    public function updateTicketIsBilled(Ticket $ticket, Request $request)
    {
        $fields = $request->validate([
            'is_billed' => 'required|boolean',
        ]);

        if ($request->user()['is_admin'] != 1) {
            return response([
                'message' => 'The user must be an admin.',
            ], 401);
        }

        // Verifica se il campo 'is_billed' è stato modificato
        $ticket->is_billed = $fields['is_billed'];
        $isValueChanged = $ticket->isDirty('is_billed');

        if ($isValueChanged) {
            $ticket->save();

            // Refresh del ticket per assicurarsi che i cast siano applicati
            $ticket->refresh();

            $update = TicketStatusUpdate::create([
                'ticket_id' => $ticket->id,
                'user_id' => $request->user()->id,
                'content' => 'Ticket impostato come: '.($fields['is_billed'] ? 'Fatturato' : 'Non fatturato'),
                'type' => 'billing',
            ]);

            // dispatch(new SendUpdateEmail($update));
        }

        return response([
            'ticket' => $ticket,
        ], 200);
    }

    public function updateTicketInvoice(Ticket $ticket, Request $request)
    {
        if ($request->user()['is_superadmin'] != 1) {
            return response([
                'message' => 'The user must be superadmin.',
            ], 401);
        }

        $fields = $request->validate([
            'invoice_id' => 'nullable|exists:invoices,id',
        ]);

        // Verifica se almeno uno dei campi è stato modificato
        $ticket->invoice_id = $request->has('invoice_id') ? $fields['invoice_id'] : $ticket->invoice_id;

        $isValueChanged = $ticket->isDirty('invoice_id');

        if ($isValueChanged) {
            $ticket->save();

            // Refresh del ticket per assicurarsi che i cast siano applicati
            $ticket->refresh();

            $invoice = Invoice::find($fields['invoice_id']);

            $update = TicketStatusUpdate::create([
                'ticket_id' => $ticket->id,
                'user_id' => $request->user()->id,
                'content' => 'Dettagli fatturazione aggiornati: '.
                    'ID Fattura: '.($fields['invoice_id'] ?? 'N/A').($invoice ? ', Numero Fattura: '.$invoice->number : ''),
                'type' => 'billing',
            ]);

            dispatch(new SendUpdateEmail($update));
        }

        return response([
            'ticket' => $ticket,
        ], 200);
    }

    public function updateTicketMissingInvoiceNote(Ticket $ticket, Request $request)
    {
        $fields = $request->validate([
            // 'invoice_id' => 'nullable|exists:invoices,id',
            'missing_invoice_note' => 'nullable|string|max:255',
        ]);

        if ($request->user()['is_superadmin'] != 1) {
            return response([
                'message' => 'The user must be superadmin.',
            ], 401);
        }

        // Verifica se almeno uno dei campi è stato modificato
        // $ticket->invoice_id = $fields['invoice_id'];

        $ticket->missing_invoice_note = $fields['missing_invoice_note'];

        // $isValueChanged = $ticket->isDirty('invoice_id') || $ticket->isDirty('missing_invoice_note');
        $isValueChanged = $ticket->isDirty('missing_invoice_note');

        if ($isValueChanged) {
            $ticket->save();

            // Refresh del ticket per assicurarsi che i cast siano applicati
            $ticket->refresh();

            $update = TicketStatusUpdate::create([
                'ticket_id' => $ticket->id,
                'user_id' => $request->user()->id,
                'content' => 'Dettagli fatturazione aggiornati: '.
                    'Nota fattura mancante: '.($fields['missing_invoice_note'] ?? 'N/A'),
                'type' => 'billing',
            ]);

            dispatch(new SendUpdateEmail($update));
        }

        return response([
            'ticket' => $ticket,
        ], 200);
    }

    public function updateTicketBillingInfo(Ticket $ticket, Request $request)
    {
        $fields = $request->validate([
            'is_billable' => 'nullable|boolean',
            'is_billed' => 'nullable|boolean',
            'bill_date' => 'nullable|date',
            'is_billing_validated' => 'sometimes|boolean',
            'billable_value_cause_id' => 'nullable|exists:billable_value_causes,id',
            'invoice_id' => ['nullable', function ($attribute, $value, $fail) {
                if (! is_null($value) && ! \App\Models\Invoice::where('id', $value)->exists()) {
                    $fail('The selected invoice does not exist.');
                }
            }],
            'missing_invoice_note' => 'nullable|string|max:255',
        ]);

        if ($request->user()['is_admin'] != 1 || ($request->user()['is_superadmin'] != 1)) {
            return response([
                'message' => 'The user must be superadmin.',
            ], 401);
        }

        // Validazione custom: is_billing_validated può essere impostato solo se is_billable è stato impostato (true o false, ma non null)
        if (isset($fields['is_billing_validated'])) {
            // Determina il valore finale di is_billable considerando che null nella richiesta significa "mantieni il valore corrente"
            $finalIsBillable = (isset($fields['is_billable']) && ($fields['is_billable'] !== null))
                ? $fields['is_billable']
                : $ticket->is_billable;

            if ($fields['is_billing_validated'] == 1 && ($finalIsBillable === null)) {
                return response([
                    'message' => 'Non è possibile validare la fatturazione se la fatturabilità del ticket non è ancora stata definita.',
                    'error' => 'is_billing_validated can only be set to true when is_billable has been explicitly set (true or false)',
                ], 422);
            }
        }

        $changes = [];
        $originalValues = [];

        // Gestione invoice_id: aggiorna sempre se presente nella richiesta (anche se null)
        if (array_key_exists('invoice_id', $fields)) {
            if ($fields['invoice_id'] !== $ticket->invoice_id) {
                $originalValues['invoice_id'] = $ticket->invoice_id;
                $ticket->invoice_id = $fields['invoice_id']; // può essere null
                $changes['invoice_id'] = $fields['invoice_id'];
            }
        }

        // Prepara gli altri campi da aggiornare e traccia le modifiche
        foreach ($fields as $field => $value) {
            if ($field === 'invoice_id') {
                continue; // già gestito sopra
            }
            if ($value !== $ticket->$field) {
                $originalValues[$field] = $ticket->$field;
                $ticket->$field = $value;
                $changes[$field] = $value;
            }
        }

        // Se non ci sono modifiche, restituisce il ticket senza salvare
        if (empty($changes)) {
            return response([
                'ticket' => $ticket,
                'message' => 'Nessuna modifica rilevata.',
            ], 200);
        }

        $ticket->save();

        // Refresh del ticket per assicurarsi che i cast siano applicati
        $ticket->refresh();

        // Genera il messaggio di log dettagliato
        $logMessages = [];

        if (isset($changes['is_billable'])) {
            $logMessages[] = 'Fatturabilità: '.($changes['is_billable'] ? 'Fatturabile' : 'Non fatturabile');
        }

        if (isset($changes['is_billed'])) {
            $logMessages[] = 'Fatturazione: '.($changes['is_billed'] ? 'Fatturato' : 'Non fatturato');
        }

        // if (isset($changes['bill_identification'])) {
        //     $logMessages[] = 'ID Fattura: '.($changes['bill_identification'] ?? 'Rimosso');
        // }
        if (isset($changes['invoice_id'])) {
            if ($changes['invoice_id']) {
                $invoice = \App\Models\Invoice::find($changes['invoice_id']);
                $invoiceText = $invoice ? $invoice->number : 'Non definita';
                $logMessages[] = 'Fattura associata: '.$invoiceText;
            } else {
                $logMessages[] = 'Fattura associata: Rimossa';
            }
        }

        if (isset($changes['missing_invoice_note'])) {
            $logMessages[] = 'Nota fattura mancante: '.($changes['missing_invoice_note'] ? $changes['missing_invoice_note'] : 'Rimossa');
        } else {
            if (array_key_exists('missing_invoice_note', $originalValues) && $originalValues['missing_invoice_note'] !== null) {
                $logMessages[] = 'Nota fattura mancante: Rimossa';
            }
        }

        if (isset($changes['bill_date'])) {
            $logMessages[] = 'Data Fatturazione: '.($changes['bill_date'] ? date('d/m/Y', strtotime($changes['bill_date'])) : 'Rimossa');
        }

        if (isset($changes['is_billing_validated'])) {
            $logMessages[] = 'Validazione: '.($changes['is_billing_validated'] ? 'Validato' : 'Non validato');
        }

        if (isset($changes['billable_value_cause_id'])) {
            $causeText = 'Non definita';
            if ($changes['billable_value_cause_id']) {
                $billableValueCause = \App\Models\BillableValueCause::find($changes['billable_value_cause_id']);
                $causeText = $billableValueCause ? $billableValueCause->name : 'Non definita';
            }
            $logMessages[] = 'Causa di fatturabilità: '.$causeText;
        }

        $update = TicketStatusUpdate::create([
            'ticket_id' => $ticket->id,
            'user_id' => $request->user()->id,
            'content' => 'Informazioni fatturazione aggiornate: '.implode(', ', $logMessages),
            'type' => 'billing',
        ]);

        // dispatch(new SendUpdateEmail($update));

        return response([
            'ticket' => $ticket,
            'changes' => $changes,
        ], 200);
    }

    public function getTicketBlame(Ticket $ticket)
    {
        return response([
            'is_form_correct' => $ticket['is_form_correct'],
            'was_user_self_sufficient' => $ticket['was_user_self_sufficient'],
            'ticket_cause_id' => $ticket['ticket_cause_id'],
        ], 200);
    }

    public function getTicketCause(Ticket $ticket, Request $request)
    {
        if (! $this->canViewTicket($request->user(), $ticket)) {
            return response([
                'message' => 'Unauthorized',
            ], 401);
        }

        return response([
            'cause' => $ticket->ticketCause,
        ], 200);
    }

    public function updateTicketBlame(Ticket $ticket, Request $request)
    {
        $fields = $request->validate([
            'was_user_self_sufficient' => 'required|boolean',
            'is_form_correct' => 'required|boolean',
            'ticket_cause_id' => 'nullable|exists:ticket_causes,id',
        ]);

        if ($request->user()['is_admin'] != 1) {
            return response([
                'message' => 'The user must be an admin.',
            ], 401);
        }

        // Ottieni i campi di $fields che hanno un valore diverso dallo stesso campo in $ticket
        $dirtyFields = array_filter($fields, function ($value, $key) use ($ticket) {
            return $value !== $ticket->$key;
        }, ARRAY_FILTER_USE_BOTH);

        $ticket->update($dirtyFields);

        foreach ($dirtyFields as $key => $value) {
            $propertyText = '';
            $newValue = '';
            switch ($key) {
                case 'was_user_self_sufficient':
                    $propertyText = 'Cliente autonomo impostato su: ';
                    $newValue = $value ? 'Si' : 'No';
                    break;
                case 'is_form_correct':
                    $propertyText = 'Form corretto impostato su: ';
                    $newValue = $value ? 'Si' : 'No';
                    break;
                case 'ticket_cause_id':
                    $propertyText = 'Causa del ticket impostata su: ';
                    if ($value) {
                        $ticketCause = TicketCause::find($value);
                        $newValue = $ticketCause ? $ticketCause->name : 'Non definita';
                    } else {
                        $newValue = 'Nessuna causa';
                    }
                    break;
                default:
                    'Errore';
                    break;
            }

            $update = TicketStatusUpdate::create([
                'ticket_id' => $ticket->id,
                'user_id' => $request->user()->id,
                'content' => $propertyText.$newValue,
                'type' => 'blame',
            ]);

            dispatch(new SendUpdateEmail($update));
        }

        return response([
            'ticket' => $ticket,
        ], 200);
    }

    public function updateTicketActualProcessingTime(Ticket $ticket, Request $request)
    {
        $fields = $request->validate([
            'actual_processing_time' => 'required|int',
        ]);

        if ($request->user()['is_admin'] != 1) {
            return response([
                'message' => 'The user must be an admin.',
            ], 401);
        }

        if ($ticket->ticketType->is_master == 1) {
            return response([
                'message' => 'Non è possibile modificare il tempo di lavorazione effettivo di un\'operazione strutturata. Va calcolato sommando i tempi dei ticket collegati.',
            ], 400);
        }

        // Se il valore è diverso da quello già esistente, lo aggiorna
        if ($ticket->actual_processing_time != $fields['actual_processing_time']) {
            // Controlli vari sul tempo e poi aggiornamento dati e registrazione modifica.

            // Il tempo deve essere maggiore o uguale a 0 e un multiplo di 10 minuti, anche per i ticket ancora aperti.
            if ($fields['actual_processing_time'] < 0) {
                return response([
                    'message' => 'Actual processing time must be greater than or equal to 0.',
                ], 400);
            }
            if ($fields['actual_processing_time'] % 10 != 0) {
                return response([
                    'message' => 'Actual processing time must be a multiple of 10 minutes.',
                ], 400);
            }

            // Se il ticket è chiuso, il tempo deve essere maggiore di 0 e almeno uguale al tempo atteso, se impostato nel tipo di ticket.
            if ($ticket->stage_id == TicketStage::where('system_key', 'closed')->value('id')) {
                if ($fields['actual_processing_time'] < 0) {
                    return response([
                        'message' => 'Actual processing time must be greater than 0 for closed tickets.',
                    ], 400);
                }

                $ticketType = $ticket->ticketType;
                if ($ticketType->expected_processing_time && ($fields['actual_processing_time'] < $ticketType->expected_processing_time)) {
                    return response([
                        'message' => 'Actual processing time for closed tickets must be greater than or equal to the expected processing time for this ticket type.',
                    ], 400);
                }
            }

            $ticket->update([
                'actual_processing_time' => $fields['actual_processing_time'],
            ]);

            $editMessage = 'Tempo di lavorazione effettivo modificato a '.
                str_pad(intval($fields['actual_processing_time'] / 60), 2, '0', STR_PAD_LEFT).':'.str_pad($fields['actual_processing_time'] % 60, 2, '0', STR_PAD_LEFT);

            $update = TicketStatusUpdate::create([
                'ticket_id' => $ticket->id,
                'user_id' => $request->user()->id,
                'content' => $editMessage,
                'type' => 'time',
            ]);

            dispatch(new SendUpdateEmail($update));
        }

        return response([
            'ticket' => $ticket,
        ], 200);
    }

    public function updateTicketWorkMode(Ticket $ticket, Request $request)
    {
        $workModes = config('app.work_modes');

        $fields = $request->validate([
            'work_mode' => ['required', 'string', 'in:'.implode(',', array_keys($workModes))],
        ]);

        if ($request->user()['is_admin'] != 1) {
            return response([
                'message' => 'The user must be an admin.',
            ], 401);
        }

        // Se il valore è diverso da quello già esistente, lo aggiorna
        if ($ticket->work_mode != $fields['work_mode']) {
            // Controlli vari sul tempo e poi aggiornamento dati e registrazione modifica.
            $ticket->update([
                'work_mode' => $fields['work_mode'],
            ]);

            $editMessage = 'Modalità di lavoro modificata in "'.$workModes[$fields['work_mode']].'"';

            $update = TicketStatusUpdate::create([
                'ticket_id' => $ticket->id,
                'user_id' => $request->user()->id,
                'content' => $editMessage,
                'type' => 'work_mode',
            ]);

            dispatch(new SendUpdateEmail($update));
        }

        return response([
            'ticket' => $ticket,
        ], 200);
    }

    public function closeTicket(Ticket $ticket, Request $request)
    {
        $user = $request->user();
        abort_unless($user->is_admin, 401, 'Only admins can close tickets.');

        $ticket = DB::transaction(function () use ($ticket, $request, $user) {
            $ticket = Ticket::lockForUpdate()->findOrFail($ticket->id);
            $closedStageId = TicketStage::where('system_key', 'closed')->value('id');
            abort_if($ticket->stage_id == $closedStageId, 409, 'Il ticket è già chiuso.');

            $fields = $this->validateClosure($ticket, $request->all(), $closedStageId, $user);
            $this->applyClosure($ticket, $fields, $closedStageId, $user);

            return $ticket;
        });

        return response(['ticket' => $ticket], 200);
    }

    private function validateClosure(Ticket $ticket, array $data, int $closedTicketStageId, User $authUser, bool $withLinkedTicket = false): array
    {
        $fields = Validator::make($data, [
            'message' => 'required|string',
            'workMode' => 'required|string',
            'isRejected' => 'required|boolean',
            'mark_form_incorrect' => $withLinkedTicket ? 'sometimes|boolean' : 'exclude',
            'no_user_response' => 'boolean',
            'sendMail' => 'sometimes|boolean',
            'sendToDataOwner' => 'sometimes|boolean',
            'ticket_cause_id' => 'nullable|required_if:isRejected,false|exists:ticket_causes,id',
            'is_billable' => 'sometimes|nullable|boolean',
            'billable_value_cause_id' => 'sometimes|nullable|exists:billable_value_causes,id',
            'is_billed' => 'sometimes|nullable|boolean',
            'invoice_id' => 'sometimes|nullable|exists:invoices,id',
            'missing_invoice_note' => 'sometimes|nullable|string|max:255',
        ])->validate();

        $superadminOnlyFields = ['is_billed', 'invoice_id', 'missing_invoice_note'];
        if (! $authUser->is_superadmin && array_intersect($superadminOnlyFields, array_keys($fields))) {
            abort(403, 'Only superadmins can update billing status, invoice and missing invoice note.');
        }

        if (
            array_key_exists('is_billable', $fields)
            && $ticket->is_billing_validated
            && $fields['is_billable'] != $ticket->is_billable
        ) {
            abort(400, 'La fatturabilità del ticket è già stata validata. Non può essere modificata.');
        }

        $ticketType = $ticket->ticketType;

        // Controlli diversi se il ticket è o meno un'operazione strutturata
        if ($ticketType->is_master == 1) {
            // Controlla se ci sono ticket slave non ancora chiusi
            $hasOpenSlaveTickets = $ticket->slaves()->where('stage_id', '!=', $closedTicketStageId)->exists();
            if ($hasOpenSlaveTickets) {
                abort(400, 'Non è possibile chiudere un\'operazione strutturata con ticket collegati ancora aperti.');
            }
        }

        // Sia operazione strutturata che progetto non richiedono il tempo di lavorazione effettivo in chiusura, perchè si calcola sommando i collegati.
        if (! $ticketType->is_master && ! $ticketType->is_project) {
            Validator::make($data, [
                'actualProcessingTime' => $fields['isRejected'] ? 'nullable|integer|min:0' : 'required|integer',
            ])->validate();
            $fields['actualProcessingTime'] = $data['actualProcessingTime'] ?? null;

            if ($fields['isRejected'] && ! $fields['actualProcessingTime']) {
                $fields['actualProcessingTime'] = $ticket->actual_processing_time
                    ?: max(10, (int) (ceil(($ticketType->expected_processing_time ?? 0) / 10) * 10));
            }

            if ($fields['actualProcessingTime'] <= 0 || ($fields['actualProcessingTime'] < ($ticketType->expected_processing_time ?? 0))) {
                abort(400, 'Actual processing time must be set and greater than or equal to the minimum processing time for this ticket type.');
            }

            if ($fields['actualProcessingTime'] % 10 != 0) {
                abort(400, 'Actual processing time must be a multiple of 10 minutes.');
            }
        }

        return $fields;
    }

    private function applyClosure(Ticket $ticket, array $fields, int $closedTicketStageId, User $authUser): void
    {
        if (! $ticket->handler) {
            $ticketGroup = $ticket->group;
            $handlerAdmin = $authUser;
            if ($ticketGroup && ! $ticketGroup->users()->where('user_id', $authUser->id)->first()) {
                // Non capita mai, ma se l'utente non è nel gruppo, si prende il primo admin del gruppo.
                $groupUser = $ticketGroup->users()->where('is_admin', 1)->first();
                if ($groupUser) {
                    $handlerAdmin = $groupUser;
                }
            }

            $ticket->update([
                'admin_user_id' => $handlerAdmin->id,
            ]);

            TicketStatusUpdate::create([
                'ticket_id' => $ticket->id,
                'user_id' => $authUser->id,
                'content' => "Modifica automatica: Ticket assegnato all'utente ".$handlerAdmin->name.' '.($handlerAdmin->surname ?? ''),
                'type' => 'assign',
            ]);
        }

        $oldStageId = $ticket->stage_id;

        $ticket->update([
            'stage_id' => $closedTicketStageId,
            'actual_processing_time' => $fields['actualProcessingTime'] ?? null,
            'work_mode' => $fields['workMode'],
            'is_rejected' => $fields['isRejected'],
            'no_user_response' => $fields['no_user_response'] ?? false,
            'ticket_cause_id' => $fields['ticket_cause_id'] ?? $ticket->ticket_cause_id,
            'is_billable' => array_key_exists('is_billable', $fields) ? $fields['is_billable'] : $ticket->is_billable,
            'billable_value_cause_id' => array_key_exists('billable_value_cause_id', $fields) ? $fields['billable_value_cause_id'] : $ticket->billable_value_cause_id,
            'is_billed' => array_key_exists('is_billed', $fields) ? $fields['is_billed'] : $ticket->is_billed,
            'invoice_id' => array_key_exists('invoice_id', $fields) ? $fields['invoice_id'] : $ticket->invoice_id,
            'missing_invoice_note' => array_key_exists('missing_invoice_note', $fields) ? $fields['missing_invoice_note'] : $ticket->missing_invoice_note,
        ]);

        if (($fields['mark_form_incorrect'] ?? false) && $fields['isRejected']) {
            $ticket->update(['is_form_correct' => false]);
        }

        $update = TicketStatusUpdate::create([
            'ticket_id' => $ticket->id,
            'user_id' => $authUser->id,
            'old_stage_id' => $oldStageId,
            'new_stage_id' => $closedTicketStageId,
            'content' => $fields['message'],
            'type' => 'closing',
            'show_to_user' => $fields['sendMail'] ?? false,
        ]);

        DB::afterCommit(function () use ($ticket, $fields, $update) {
            rescue(fn () => $ticket->invalidateCache());
            rescue(fn () => dispatch(new SendUpdateEmail($update)));

            if ($fields['sendMail'] ?? false) {
                rescue(fn () => dispatch(new SendCloseTicketEmail($ticket, $fields['message'], $ticket->brandUrl())));
            }

            if ($fields['sendToDataOwner'] ?? false) {
                rescue(function () use ($ticket, $fields) {
                    if (filter_var($ticket->company->data_owner_email, FILTER_VALIDATE_EMAIL)) {
                        dispatch(new SendCloseTicketEmail($ticket, $fields['message'], $ticket->brandUrl(), true));
                    }
                });
            }
        });
    }

    public function assignToGroup(Ticket $ticket, Request $request)
    {

        $request->validate([
            'group_id' => 'required|int',
        ]);
        $user = $request->user();
        if ($user['is_admin'] != 1) {
            return response([
                'message' => 'The user must be an admin.',
            ], 401);
        }

        $group = Group::where('id', $request->group_id)->first();

        if ($group == null) {
            return response([
                'message' => 'Group not found',
            ], 404);
        }

        $ticket->update([
            'group_id' => $request->group_id,
        ]);

        $update = TicketStatusUpdate::create([
            'ticket_id' => $ticket->id,
            'user_id' => $request->user()->id,
            'content' => 'Ticket assegnato al gruppo '.$group->name,
            'type' => 'group_assign',
        ]);

        dispatch(new SendUpdateEmail($update));

        // Va rimosso l'utente assegnato al ticket se non fa parte del gruppo
        if ($ticket->admin_user_id && ! $group->users()->where('user_id', $ticket->admin_user_id)->first()) {
            $old_handler = User::find($ticket->admin_user_id);
            $ticket->update(['admin_user_id' => null]);

            $update = TicketStatusUpdate::create([
                'ticket_id' => $ticket->id,
                'user_id' => $request->user()->id,
                'content' => "Modifica automatica: Ticket rimosso dall'utente ".$old_handler->name.', perchè non è del gruppo '.$group->name,
                'type' => 'assign',
            ]);

            // Va modificato lo stato se viene rimosso l'utente assegnato al ticket. (solo se il ticket non è stato già chiuso)
            $newTicketStageId = TicketStage::where('system_key', 'new')->value('id');
            $closedTicketStageId = TicketStage::where('system_key', 'closed')->value('id');

            if ($ticket->stage_id != $newTicketStageId && $ticket->stage_id != $closedTicketStageId) {
                $oldStageId = $ticket->stage_id;
                $ticket->update(['stage_id' => $newTicketStageId]);
                $newStageText = TicketStage::find($newTicketStageId)->name;

                $update = TicketStatusUpdate::create([
                    'ticket_id' => $ticket->id,
                    'user_id' => $request->user()->id,
                    'old_stage_id' => $oldStageId,
                    'new_stage_id' => $newTicketStageId,
                    'content' => 'Modifica automatica: Stato del ticket modificato in "'.$newStageText.'"',
                    'type' => 'status',
                ]);

                // Invalida la cache per chi ha creato il ticket e per i referenti.
                $ticket->invalidateCache();
            }
        }

        return response([
            'ticket' => $ticket,
        ], 200);
    }

    public function assignToAdminUser(Ticket $ticket, Request $request)
    {

        $request->validate([
            'admin_user_id' => 'required|int',
        ]);
        $isAdminRequest = $request->user()['is_admin'] == 1;

        if (! $isAdminRequest) {
            return response([
                'message' => 'The user must be an admin.',
            ], 401);
        }

        $ticket->update([
            'admin_user_id' => $request->admin_user_id,
        ]);

        $adminUser = User::where('id', $request->admin_user_id)->first();

        $update = TicketStatusUpdate::create([
            'ticket_id' => $ticket->id,
            'user_id' => $request->user()->id,
            'content' => "Ticket assegnato all'utente ".$adminUser->name.' '.($adminUser->surname ?? ''),
            'type' => 'assign',
        ]);

        // Spostato dopo lo status update così la mail prende lo stato aggiornato
        // dispatch(new SendUpdateEmail($update));

        $newTicketStageId = TicketStage::where('system_key', 'new')->value('id');
        $assignedTicketStageId = TicketStage::where('system_key', 'assigned')->value('id');

        // Se lo stato è 'Nuovo' aggiornarlo in assegnato
        if ($ticket->stage_id == $newTicketStageId) {
            $oldStageId = $ticket->stage_id;
            $ticket->update(['stage_id' => $assignedTicketStageId]);
            $newStageText = TicketStage::find($assignedTicketStageId)->name;

            $update = TicketStatusUpdate::create([
                'ticket_id' => $ticket->id,
                'user_id' => $request->user()->id,
                'old_stage_id' => $oldStageId,
                'new_stage_id' => $assignedTicketStageId,
                'content' => 'Modifica automatica: Stato del ticket modificato in "'.$newStageText.'"',
                'type' => 'status',
            ]);

            // Invalida la cache per chi ha creato il ticket e per i referenti.
            $ticket->invalidateCache();
        }

        dispatch(new SendUpdateEmail($update));

        return response([
            'ticket' => $ticket,
        ], 200);
    }

    public function files(Ticket $ticket, Request $request)
    {
        $user = $request->user();
        if (! $user->is_admin && ! $this->canViewTicket($user, $ticket)) {
            return response(['message' => 'Unauthorized.'], 403);
        }

        $isAdminRequest = $user->is_admin;

        if ($isAdminRequest) {
            $files = TicketFile::where('ticket_id', $ticket->id)->get();
        } else {
            $files = TicketFile::where(['ticket_id' => $ticket->id, 'is_deleted' => false])->get();
        }

        $files->each(function ($file) use ($user, $ticket) {
            $file->setAttribute('can_delete', ! $file->is_deleted && $this->canDeleteTicketFile($user, $ticket, $file));
        });

        return response([
            'files' => $files,
        ], 200);
    }

    public function storeFile($id, Request $request)
    {
        $authUser = $request->user();
        $ticket = Ticket::findOrFail($id);
        $selectedCompanyId = $this->getSelectedCompanyId($authUser);
        if (! $authUser->is_admin && (! $selectedCompanyId || $selectedCompanyId != $ticket->company_id)) {
            return response(['message' => 'Unauthorized.'], 401);
        }

        if ($request->file('file') != null) {
            $file = $request->file('file');
            $file_name = time().'_'.$file->getClientOriginalName();
            $path = FileUploadController::storagePathPrefix().$id.'/'.$file_name;
            $storeFile = FileUploadController::storeFile($file, FileUploadController::storagePathPrefix().'tickets/'.$id.'/', $file_name);
            $ticketFile = TicketFile::create([
                'ticket_id' => $id,
                'user_id' => $request->user()->id,
                'filename' => $file->getClientOriginalName(),
                'path' => $path,
                'extension' => $file->getClientOriginalExtension(),
                'mime_type' => $file->getMimeType(),
                'size' => $file->getSize(),
            ]);

            return response([
                'ticketFile' => $ticketFile,
            ], 200);
        }
    }

    public function storeFiles($id, Request $request)
    {

        $authUser = $request->user();
        $ticket = Ticket::findOrFail($id);

        $selectedCompanyId = $this->getSelectedCompanyId($authUser);
        if (! $authUser->is_admin && (! $selectedCompanyId || $selectedCompanyId != $ticket->company_id)) {
            return response([
                'message' => 'Unauthorized.',
            ], 401);
        }

        if ($request->hasFile('files')) {
            $files = $request->file('files');
            $storedFiles = [];
            $count = 0;
            if (is_array($files)) {
                foreach ($files as $file) {
                    $file_name = time().'_'.$file->getClientOriginalName();
                    $path = FileUploadController::storagePathPrefix().$id.'/'.$file_name;
                    $storeFile = FileUploadController::storeFile($file, FileUploadController::storagePathPrefix().'tickets/'.$id.'/', $file_name);
                    $ticketFile = TicketFile::create([
                        'ticket_id' => $id,
                        'user_id' => $authUser->id,
                        'filename' => $file->getClientOriginalName(),
                        'path' => $path,
                        'extension' => $file->getClientOriginalExtension(),
                        'mime_type' => $file->getMimeType(),
                        'size' => $file->getSize(),
                    ]);

                    $storedFiles[] = $ticketFile;
                    $count++;
                }
            } else {
                $file_name = time().'_'.$files->getClientOriginalName();
                $path = FileUploadController::storagePathPrefix().$id.'/'.$file_name;
                $storeFile = FileUploadController::storeFile($files, FileUploadController::storagePathPrefix().'tickets/'.$id.'/', $file_name);
                $ticketFile = TicketFile::create([
                    'ticket_id' => $id,
                    'user_id' => $authUser->id,
                    'filename' => $files->getClientOriginalName(),
                    'path' => $path,
                    'extension' => $files->getClientOriginalExtension(),
                    'mime_type' => $files->getMimeType(),
                    'size' => $files->getSize(),
                ]);

                $storedFiles[] = $ticketFile;
                $count++;
            }

            return response([
                'ticketFiles' => $storedFiles,
                'filesCount' => $count,
            ], 200);
        }

        return response([
            'message' => 'No files uploaded.',
        ], 400);
    }

    public function generatedSignedUrlForFile($id, Request $request)
    {
        $ticketFile = TicketFile::with('ticket')->findOrFail($id);
        $user = $request->user();
        if (! $user->is_admin && ($ticketFile->is_deleted || ! $this->canViewTicket($user, $ticketFile->ticket))) {
            return response(['message' => 'Unauthorized.'], 403);
        }

        $url = FileUploadController::generateSignedUrlForFile($ticketFile->path);

        return response([
            'url' => $url,
        ], 200);
    }

    public function deleteFile($id, Request $request)
    {
        $user = $request->user();

        $ticketFile = TicketFile::with('ticket')->findOrFail($id);

        if (! $this->canDeleteTicketFile($user, $ticketFile->ticket, $ticketFile)) {
            return response(['message' => 'Unauthorized.'], 403);
        }

        $success = $ticketFile->update([
            'is_deleted' => true,
        ]);

        if (! $success) {
            return response([
                'message' => 'Error deleting file.',
            ], 500);
        }

        return response([
            'message' => 'File deleted.',
        ], 200);
    }

    private function canDeleteTicketFile($user, Ticket $ticket, TicketFile $file): bool
    {
        if ($user->is_admin) {
            return true;
        }

        if (! $this->canViewTicket($user, $ticket)) {
            return false;
        }

        return ($file->user_id !== null && (int) $file->user_id === (int) $user->id)
            || ($user->is_company_admin && $ticket->company_id !== null
                && $file->user_id !== null
                && $file->uploader()->where('is_admin', false)->where('is_superadmin', false)->exists()
                && $user->companies()->where('companies.id', $ticket->company_id)->exists());
    }

    public function recoverFile($id, Request $request)
    {
        $user = $request->user();

        if ($user['is_admin'] != 1) {
            return response([
                'message' => 'Only admins can retcover files.',
            ], 401);
        }

        $ticketFile = TicketFile::where('id', $id)->first();

        $success = $ticketFile->update([
            'is_deleted' => false,
        ]);

        if (! $success) {
            return response([
                'message' => 'Error recovering file.',
            ], 500);
        }

        return response([
            'message' => 'File recovered.',
        ], 200);
    }

    /**
     * Show only the tickets belonging to the authenticated admin groups.
     */
    public function adminGroupsTickets(Request $request)
    {

        $user = $request->user();

        if ($user['is_admin'] != 1) {
            return response([
                'message' => 'The user must be an admin.',
            ], 401);
        }

        $groups = $user->groups;

        $withClosed = $request->query('with-closed') == 'true' ? true : false;
        $closedStageId = TicketStage::where('system_key', 'closed')->value('id');

        if ($withClosed) {
            $tickets = Ticket::whereIn('group_id', $groups->pluck('id'))->with('user')->get();
        } else {
            $tickets = Ticket::where('stage_id', '!=', $closedStageId)->whereIn('group_id', $groups->pluck('id'))->with('user')->get();
        }

        return response([
            'tickets' => $tickets,
        ], 200);
    }

    /**
     * Show all tickets (if superadmin) or only the tickets belonging to the authenticated admin groups.
     */
    public function adminGroupsBillingTickets(Request $request)
    {
        // Se si vuole mostrare tutti i ticket a prescindere dal gruppo serve un superadmin. altrimenti si fanno vedere tutti e amen.
        $user = $request->user();

        if ($user['is_admin'] != 1) {
            return response([
                'message' => 'The user must be at least an admin.',
            ], 401);
        }

        $withClosed = $request->query('with-closed') == 'true' ? true : false;
        $withSet = $request->query('with-set') == 'true' ? true : false;
        $withValidated = $request->query('with-validated') == 'true' ? true : false;
        $companyId = $request->query('company') ? intval($request->query('company')) : null;

        if ($user['is_superadmin'] == 1) {
            $ticketsQuery = Ticket::with('stage')->with('invoice');
        } else {
            $groups = $user->groups;
            $ticketsQuery = Ticket::with('stage')->with('invoice')->whereIn('group_id', $groups->pluck('id'));
        }

        if ($request->query('with-rejected') !== 'true') {
            $ticketsQuery->where(function ($query) {
                $query->where('is_rejected', false)->orWhereNull('is_rejected');
            });
        }

        if (! $withSet) {
            $ticketsQuery->where('is_billable', null);
        }
        if (! $withClosed) {
            $closedStageId = TicketStage::where('system_key', 'closed')->value('id');
            $ticketsQuery->where('stage_id', '!=', $closedStageId);
        }
        if (! $withValidated) {
            $ticketsQuery->where('is_billing_validated', false);
        }
        if ($companyId) {
            $ticketsQuery->where('company_id', $companyId);
        }

        return response([
            'tickets' => $ticketsQuery->get(),
        ], 200);
    }

    /**
     * Show counters of all tickets (if superadmin) or only those belonging to the authenticated admin groups.
     */
    public function adminGroupsBillingCounters(Request $request)
    {
        $user = $request->user();

        if ($user['is_admin'] != 1) {
            return response([
                'message' => 'The user must be at least an admin.',
            ], 401);
        }

        $closedStageId = TicketStage::where('system_key', 'closed')->value('id');

        if ($user['is_superadmin'] == 1) {
            $counters = [
                'billable_missing' => 0,
                'billing_validation_missing' => 0,
                'billed_invoice_missing' => 0,
                'all_validated_billed_missing' => 0,
                'billable_validated_billed_missing' => 0,
                'billed_bill_date_missing' => 0,
                'open_billable_missing' => 0,
                'open_billing_validation_missing' => 0,
                'open_all_validated_billed_missing' => 0,
                'open_billable_validated_billed_missing' => 0,
                'open_billed_invoice_missing' => 0,
                'open_billed_bill_date_missing' => 0,
            ];
            // Singola query ottimizzata per tutti i contatori
            $counters = DB::selectOne('
                SELECT 
                    COUNT(CASE WHEN is_billable IS NULL THEN 1 END) as billable_missing,
                    COUNT(CASE WHEN is_billing_validated = 0 THEN 1 END) as billing_validation_missing,
                    COUNT(CASE WHEN is_billed = 1 AND invoice_id IS NULL AND missing_invoice_note IS NULL THEN 1 END) as billed_invoice_missing,
                    COUNT(CASE WHEN is_billing_validated = 1 AND is_billed = 0 THEN 1 END) as all_validated_billed_missing,
                    COUNT(CASE WHEN is_billable = 1 AND is_billing_validated = 1 AND is_billed = 0 THEN 1 END) as billable_validated_billed_missing,
                    COUNT(CASE WHEN is_billed = 1 AND bill_date IS NULL THEN 1 END) as billed_bill_date_missing,
                    COUNT(CASE WHEN is_billable IS NULL AND stage_id != ? THEN 1 END) as open_billable_missing,
                    COUNT(CASE WHEN is_billing_validated = 0 AND stage_id != ? THEN 1 END) as open_billing_validation_missing,
                    COUNT(CASE WHEN is_billed = 1 AND invoice_id IS NULL AND missing_invoice_note IS NULL AND stage_id != ? THEN 1 END) as open_billed_invoice_missing,
                    COUNT(CASE WHEN is_billing_validated = 1 AND is_billed = 0 AND stage_id != ? THEN 1 END) as open_all_validated_billed_missing,
                    COUNT(CASE WHEN is_billable = 1 AND is_billing_validated = 1 AND is_billed = 0 AND stage_id != ? THEN 1 END) as open_billable_validated_billed_missing,
                    COUNT(CASE WHEN is_billed = 1 AND bill_date IS NULL AND stage_id != ? THEN 1 END) as open_billed_bill_date_missing
                FROM tickets
            ', [$closedStageId, $closedStageId, $closedStageId, $closedStageId, $closedStageId, $closedStageId]);

            $counters = [
                'billable_missing' => $counters->billable_missing,
                'billing_validation_missing' => $counters->billing_validation_missing,
                'all_validated_billed_missing' => $counters->all_validated_billed_missing,
                'billable_validated_billed_missing' => $counters->billable_validated_billed_missing,
                'billed_invoice_missing' => $counters->billed_invoice_missing,
                'billed_bill_date_missing' => $counters->billed_bill_date_missing,
                'open_billable_missing' => $counters->open_billable_missing,
                'open_billing_validation_missing' => $counters->open_billing_validation_missing,
                'open_all_validated_billed_missing' => $counters->open_all_validated_billed_missing,
                'open_billable_validated_billed_missing' => $counters->open_billable_validated_billed_missing,
                'open_billed_invoice_missing' => $counters->open_billed_invoice_missing,
                'open_billed_bill_date_missing' => $counters->open_billed_bill_date_missing,
            ];
        } else {
            $counters = [
                'billable_to_set' => 0,
            ];
            $groups = $user->groups;
            $counters['billable_to_set'] += Ticket::whereIn('group_id', $groups->pluck('id'))
                ->where('is_billable', null)
                ->count();
        }

        return response([
            'counters' => $counters,
        ], 200);
    }

    /**
     * Show counters of all tickets (if superadmin) or only those belonging to the authenticated admin groups.
     */
    public function adminSchedulingTimeCounters(Request $request)
    {
        $user = $request->user();

        if ($user['is_superadmin'] != 1) {
            return response([
                'message' => 'Unauthorized.',
            ], 401);
        }

        $closedStageId = TicketStage::where('system_key', 'closed')->value('id');

        // Query ottimizzata per contare i ticket di tipo scheduling non ancora approvati
        $counters = DB::selectOne('
            SELECT 
                COUNT(CASE WHEN t.stage_id != ? AND t.is_scheduling_time_approved = 0 THEN 1 END) as still_open,
                COUNT(CASE WHEN t.stage_id = ? AND t.is_scheduling_time_approved = 0 THEN 1 END) as to_approve,
                COUNT(CASE WHEN t.stage_id = ? AND t.is_scheduling_time_approved = 0 AND EXISTS (
                    SELECT 1 FROM tickets s WHERE s.scheduling_id = t.id LIMIT 1
                ) THEN 1 END) as to_approve_with_slaves,
                COUNT(CASE WHEN t.stage_id = ? AND t.is_scheduling_time_approved = 0 AND NOT EXISTS (
                    SELECT 1 FROM tickets s WHERE s.scheduling_id = t.id LIMIT 1
                ) THEN 1 END) as to_approve_without_slaves
            FROM tickets t
            INNER JOIN ticket_types tt ON t.type_id = tt.id
            WHERE tt.is_scheduling = 1
        ', [$closedStageId, $closedStageId, $closedStageId, $closedStageId]);

        $counters = [
            'still_open' => $counters->still_open,
            'to_approve' => $counters->to_approve,
            'to_approve_with_slaves' => $counters->to_approve_with_slaves,
            'to_approve_without_slaves' => $counters->to_approve_without_slaves,
        ];

        return response([
            'counters' => $counters,
        ], 200);
    }

    /**
     * Show closing messages of the ticket
     */
    public function closingMessages(Ticket $ticket, Request $request)
    {
        $user = $request->user();
        $selectedCompanyId = $this->getSelectedCompanyId($user);

        if ($user['is_admin'] != 1
            && (! $selectedCompanyId || $selectedCompanyId != $ticket->company_id)
            && ! $this->canAccessMainTicket($user, $ticket)) {
            return response([
                'message' => 'Unauthorized',
            ], 401);
        }

        $closingUpdates = TicketStatusUpdate::where('ticket_id', $ticket->id)->where('type', 'closing')->get();

        return response([
            'closing_messages' => $closingUpdates,
        ], 200);
    }

    /**
     * Prende tutti i ticket associati a questa operazione strutturata.
     */
    public function getSlaveTickets(Ticket $ticket, Request $request)
    {
        $user = $request->user();
        $selectedCompanyId = $this->getSelectedCompanyId($user);

        if ($user['is_admin'] != 1 &&
            ! ($user['is_company_admin'] == 1 && $selectedCompanyId && $ticket->company_id == $selectedCompanyId)) {
            return response([
                'message' => 'Unauthorized',
            ], 401);
        }

        $slaveTickets = $ticket->slaves;

        foreach ($slaveTickets as $slaveTicket) {
            $slaveTicket->setVisible([
                'id',
                'company_id',
                'stage_id',
                'description',
                'group_id',
                'created_at',
                'type_id',
                'source',
                'parent_ticket_id',
                'master_id',
                'scheduling_id',
                'grouping_id',
                'project_id',
            ]);
            $slaveTicket->user_full_name =
                $slaveTicket->user->is_admin == 1
                ? $this->supportUserDisplayName($slaveTicket->user, $user)
                : ($slaveTicket->user->surname
                    ? $slaveTicket->user->surname.' '.strtoupper(substr($slaveTicket->user->name, 0, 1)).'.'
                    : $slaveTicket->user->name
                );
            $slaveTicket->makeVisible(['user_full_name']);

            // Nome tipo ticket
            $ticketType = $slaveTicket->ticketType;
            $slaveTicket->ticket_type_name = $ticketType ? $ticketType->name : null;
            $slaveTicket->makeVisible(['ticket_type_name']);

            // Gestore (admin_user)
            $adminUser = $slaveTicket->adminUser;
            if ($adminUser) {
                $slaveTicket->admin_user_full_name = $adminUser->surname
                    ? $adminUser->surname.' '.strtoupper(substr($adminUser->name, 0, 1)).'.'
                    : $adminUser->name;
                $slaveTicket->makeVisible(['admin_user_full_name']);
            } else {
                $slaveTicket->admin_user_full_name = null;
                $slaveTicket->makeVisible(['admin_user_full_name']);
            }

            $referer = $slaveTicket->referer;
            if ($referer) {
                $slaveTicket->referer_full_name =
                    $referer->surname
                    ? $referer->surname.' '.strtoupper(substr($referer->name, 0, 1)).'.'
                    : $referer->name;
                $slaveTicket->makeVisible(['referer_full_name']);
            }
            $slaveTicket->ticket_type_name = $slaveTicket->ticketType ? $slaveTicket->ticketType->name : '';
            $slaveTicket->makeVisible(['ticket_type_name']);
        }

        return response([
            'slave_tickets' => $slaveTickets,
        ], 200);
    }

    // Attività programmate disponibili per il ticket (tra cui scegliere per collegarlo)

    /**
     * Restituisce i counter dei ticket validati ma non ancora fatturati (a prescindere da fatturabile o no), suddivisi per azienda,
     * e il counter di quanti di questi sono ancora aperti (per azienda).
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function getBilledMissingByCompany(Request $request)
    {
        $user = $request->user();

        if ($user['is_admin'] != 1) {
            return response([
                'message' => 'The user must be at least an admin.',
            ], 401);
        }

        $closedStageId = TicketStage::where('system_key', 'closed')->value('id');

        // Query: raggruppa per company_id e conta i ticket validati ma non ancora fatturati (a prescindere da fatturabile o no), e quelli ancora aperti, includendo anche il nome azienda
        $results = DB::select('
            SELECT 
                t.company_id,
                c.name as company_name,
                COUNT(CASE WHEN t.is_billing_validated = 1 AND t.is_billed = 0 THEN 1 END) as companies_billed_missing,
                COUNT(CASE WHEN t.is_billing_validated = 1 AND t.is_billed = 0 AND t.stage_id != ? THEN 1 END) as open_companies_billed_missing
            FROM tickets t
            LEFT JOIN companies c ON t.company_id = c.id
            GROUP BY t.company_id, c.name
            ORDER BY c.name ASC
        ', [$closedStageId]);

        // Restituisce un array associativo company_id => [company_name, billed_missing, open_billed_missing]
        $counters = [];
        foreach ($results as $row) {
            $counters[$row->company_id] = [
                'company_name' => $row->company_name,
                'company_billed_missing' => $row->companies_billed_missing,
                'open_company_billed_missing' => $row->open_companies_billed_missing,
            ];
        }

        return response([
            'counters' => $counters,
        ], 200);
    }

    public function getAvailableSchedulingTickets(Ticket $ticket, Request $request)
    {
        $user = $request->user();

        if ($user['is_admin'] != 1) {
            return response([
                'message' => 'Unauthorized',
            ], 401);
        }

        if ($ticket->ticketType->is_scheduling == 1) {
            return response([
                'message' => 'This is a scheduling ticket. Scheduling tickets cannot be connected to other scheduling tickets.',
            ], 400);
        }
        if ($ticket->ticketType->project_id != null) {
            return response([
                'message' => 'This is already connected to a project. A ticket can only be connected to a project or a scheduling ticket. Not both.',
            ], 400);
        }

        $schedulingTickets = Ticket::whereHas('ticketType', function ($query) {
            $query->where('is_scheduling', true);
        })->where('company_id', $ticket->company_id)
            ->where('id', '!=', $ticket->id)
        // ->with([
        //     'referer' => function ($query) {
        //         $query->select('id', 'name', 'surname', 'email');
        //     },
        //     'refererIt' => function ($query) {
        //         $query->select('id', 'name', 'surname', 'email');
        //     },
        //     'user' => function ($query) {
        //         $query->select('id', 'name', 'surname', 'email', 'is_admin');
        //     },
        //     'stage' => function ($query) {
        //         $query->select('id', 'name');
        //     },
        //     'ticketType' => function ($query) {
        //         $query->select('id', 'name', 'is_scheduling');
        //     },
        // ])
            ->get();

        $schedulingTickets->each(function ($schedulingTicket) use ($user) {
            $schedulingTicket->user_full_name =
                $schedulingTicket->user->is_admin == 1
                ? $this->supportUserDisplayName($schedulingTicket->user, $user)
                : ($schedulingTicket->user->surname
                    ? $schedulingTicket->user->surname.' '.strtoupper(substr($schedulingTicket->user->name, 0, 1)).'.'
                    : $schedulingTicket->user->name
                );
            $schedulingTicket->makeVisible(['user_full_name']);

            // Nome tipo ticket
            $ticketType = $schedulingTicket->ticketType;
            $schedulingTicket->ticket_type_name = $ticketType ? $ticketType->name : null;
            $schedulingTicket->makeVisible(['ticket_type_name']);

            // Gestore (admin_user)
            $adminUser = $schedulingTicket->adminUser;
            if ($adminUser) {
                $schedulingTicket->admin_user_full_name = $adminUser->surname
                    ? $adminUser->surname.' '.strtoupper(substr($adminUser->name, 0, 1)).'.'
                    : $adminUser->name;
                $schedulingTicket->makeVisible(['admin_user_full_name']);
            } else {
                $schedulingTicket->admin_user_full_name = null;
                $schedulingTicket->makeVisible(['admin_user_full_name']);
            }

            $referer = $schedulingTicket->referer;
            if ($referer) {
                $schedulingTicket->referer_full_name =
                    $referer->surname
                    ? $referer->surname.' '.strtoupper(substr($referer->name, 0, 1)).'.'
                    : $referer->name;
                $schedulingTicket->makeVisible(['referer_full_name']);
            }
        });

        return response([
            'available_scheduling_tickets' => $schedulingTickets,
        ], 200);
    }

    // Gestisce il collegamento di un ticket ad una attività programmata
    public function connectToSchedulingTicket(Ticket $ticket, Request $request)
    {
        $user = $request->user();

        if ($user['is_admin'] != 1) {
            return response([
                'message' => 'Unauthorized',
            ], 401);
        }

        if ($ticket->ticketType->is_scheduling == 1) {
            return response([
                'message' => 'Cannot connect a scheduling ticket to another scheduling ticket.',
            ], 400);
        }
        if ($ticket->ticketType->is_project == 1) {
            return response([
                'message' => 'This ticket is a project ticket. A project cannot be connected to a scheduling ticket.',
            ], 400);
        }
        if ($ticket->project_id != null) {
            return response([
                'message' => 'This is already connected to a project. A ticket can only be connected to a project or a scheduling ticket. Not both.',
            ], 400);
        }

        $fields = $request->validate([
            'scheduling_id' => 'required|int',
        ]);

        $schedulingTicket = Ticket::where('id', $fields['scheduling_id'])->whereHas('ticketType', function ($query) {
            $query->where('is_scheduling', true);
        })->first();

        if (! $schedulingTicket) {
            return response([
                'message' => 'Scheduling ticket not found.',
            ], 404);
        }

        if ($ticket->scheduling_id == $schedulingTicket->id) {
            return response([
                'message' => 'This ticket is already connected to the selected scheduling.',
            ], 400);
        }

        DB::beginTransaction();

        try {
            $warning = '';

            $oldSchedulingId = $ticket->scheduling_id;

            $ticketIdsBySchedulingId = [$oldSchedulingId => [$ticket->id]];

            // Assegna il ticket all'attività programmata
            $ticket->update(['scheduling_id' => $schedulingTicket->id]);

            // Se il ticket è un master (operazione strutturata), assegna anche tutti i suoi slave
            if ($ticket->ticketType->is_master == 1) {
                $slaveTickets = $ticket->slaves; // Dell'operazione strutturata
                $slaveCount = $slaveTickets->count();

                if ($slaveCount > 0) {
                    // Raggruppa gli slave per scheduling_id corrente
                    $slavesBySchedulingId = $slaveTickets->groupBy('scheduling_id');
                    $slavesUpdated = false;

                    foreach ($slavesBySchedulingId as $currentSchedulingId => $slavesGroup) {
                        $slaveIds = $slavesGroup->pluck('id')->toArray();
                        $hasChanges = false;

                        // Aggiorna tutti gli slave di questo gruppo al nuovo scheduling
                        foreach ($slavesGroup as $slaveTicket) {
                            if ($slaveTicket->scheduling_id != $schedulingTicket->id) {
                                $slaveTicket->update(['scheduling_id' => $schedulingTicket->id]);
                                $slavesUpdated = true;
                                $hasChanges = true;
                            }
                        }

                        // Crea un log per questo gruppo di slave (se almeno uno è stato modificato)
                        if ($hasChanges) {
                            $ticketIdsBySchedulingId[$currentSchedulingId] = array_merge($ticketIdsBySchedulingId[$currentSchedulingId], $slaveIds);
                        }
                    }

                    if ($slavesUpdated) {
                        $warning .= "Attenzione: Questo è un tipo operazione strutturata. Sono stati collegati automaticamente anche i {$slaveCount} ticket associati. ";
                    }
                }
            }

            // Se il ticket ha un master, rimuovi l'associazione del master all'attività programmata precedente, perchè uno dei figli non è più associato a quella. Il master può essere associato solo se tutti i figli sono associati alla stessa.
            if ($ticket->master_id != null) {
                $masterTicket = Ticket::find($ticket->master_id);
                if ($masterTicket) {
                    // Se tutti i figli del master sono ora associati alla stessa attività programmata, associa anche il master a quell'attività programmata.
                    $allSlaves = $masterTicket->slaves;
                    $allSlavesAssociatedToSameScheduling = true;
                    foreach ($allSlaves as $slave) {
                        if ($slave->scheduling_id != $schedulingTicket->id) {
                            $allSlavesAssociatedToSameScheduling = false;
                            break;
                        }
                    }

                    if ($allSlavesAssociatedToSameScheduling) {
                        $oldMasterSchedulingId = $masterTicket->scheduling_id;
                        $masterTicket->update(['scheduling_id' => $schedulingTicket->id]);
                        $ticketIdsBySchedulingId[$oldMasterSchedulingId] = array_merge($ticketIdsBySchedulingId[$oldMasterSchedulingId], [$masterTicket->id]);
                        $warning .= "Attenzione: Questo ticket è associato ad un'operazione strutturata. Poiché tutti i ticket associati sono collegati alla stessa attività programmata, anche l'operazione strutturata è stata collegata automaticamente a tale attività programmata. ";
                    }

                    // Questa operazione va dopo il controllo di sugli slave, per motivi di log. (se è entrato nel blocco precedente usa quel log, altrimenti usa questo)
                    // Se il master è associato a un'attività programmata diversa da quella appena assegnata al figlio, rimuovi l'associazione del master.
                    if ($masterTicket->scheduling_id != null && $masterTicket->scheduling_id != $schedulingTicket->id) {
                        $oldMasterSchedulingId = $masterTicket->scheduling_id;
                        $masterTicket->update(['scheduling_id' => null]);
                        $this->createEditSchedulingLog($oldMasterSchedulingId, null, [$masterTicket->id], $user->id);
                        $warning .= "Attenzione: Questo ticket è associato ad un'operazione strutturata. L'operazione strutturata è stata rimossa dall'attività programmata a cui era associato in precedenza. ";
                    }
                }

            }

            foreach ($ticketIdsBySchedulingId as $schedulingId => $ticketIds) {
                // Crea un log per ogni scheduling id coinvolto
                $this->createEditSchedulingLog($schedulingId, $schedulingTicket->id, $ticketIds, $user->id);
            }

            DB::commit();

            return response([
                'ticket' => $ticket,
                'warning' => $warning ?? null,
            ], 200);
        } catch (\Exception $e) {
            DB::rollBack();

            return response([
                'message' => 'Errore durante il collegamento all\'attività programmata: '.$e->getMessage(),
            ], 500);
        }
    }

    // Rimuove il collegamento all'attività programmata
    public function removeSchedulingConnection(Ticket $ticket, Request $request)
    {
        $user = $request->user();

        if ($user['is_admin'] != 1) {
            return response([
                'message' => 'Unauthorized',
            ], 401);
        }

        if ($ticket->scheduling_id == null) {
            return response([
                'message' => 'This ticket is not connected to any scheduling.',
            ], 400);
        }

        DB::beginTransaction();

        try {
            $warning = '';
            $oldSchedulingId = $ticket->scheduling_id;

            // Rimuovi l'associazione all'attività programmata
            $ticket->update(['scheduling_id' => null]);

            $ticketIdsBySchedulingId = [$oldSchedulingId => [$ticket->id]];

            // Se il ticket ha un master, scollega il master dall'attività programmata.
            if ($ticket->master_id != null) {
                $masterTicket = Ticket::find($ticket->master_id);
                if ($masterTicket && $masterTicket->scheduling_id != null) {
                    $ticketIdsBySchedulingId[$masterTicket->scheduling_id][] = $masterTicket->id;
                    $masterTicket->update(['scheduling_id' => null]);
                    $warning .= "Attenzione: Questo ticket è associato ad un'operazione strutturata. L'operazione strutturata è stata rimossa dall'attività programmata a cui era associata in precedenza.";
                }
            }

            foreach ($ticketIdsBySchedulingId as $schedulingId => $ticketIds) {
                // Crea uno o due log in base a se il master era associato o no alla stessa attività (dovrebbe esserlo)
                $this->createEditSchedulingLog($schedulingId, null, $ticketIds, $user->id);
            }

            // Se il ticket è un master non si deve fare altro, perchè gli slave possono essere associati singolarmente anche ad attività diverse.

            DB::commit();

            return response([
                'ticket' => $ticket,
                'warning' => $warning ?? null,
            ], 200);
        } catch (\Exception $e) {
            DB::rollBack();

            return response([
                'message' => 'Errore durante la rimozione del collegamento all\'attività programmata: '.$e->getMessage(),
            ], 500);
        }
    }

    // Gestisce i log di modifica dell'attività programmata per uno o più ticket
    private function createEditSchedulingLog($oldSchedulingId, $newSchedulingId, array $ticketIds, $userId)
    {
        $tickets = Ticket::whereIn('id', $ticketIds)->get();
        if ($tickets->isEmpty()) {
            return;
        }

        // Se non ci sono cambiamenti, non fare nulla
        if ($oldSchedulingId == $newSchedulingId) {
            return;
        }

        // Recupera i ticket di scheduling coinvolti
        $oldSchedulingTicket = $oldSchedulingId ? Ticket::find($oldSchedulingId) : null;
        $newSchedulingTicket = $newSchedulingId ? Ticket::find($newSchedulingId) : null;

        // Prepara i messaggi usando il plurale appropriato
        $ticketCount = count($ticketIds);
        $ticketNumbers = '#'.implode(', #', $ticketIds);
        $verbSingular = $ticketCount === 1;

        // Determina il tipo di operazione e genera il contenuto del log
        $content = '';

        if ($oldSchedulingId == null && $newSchedulingId != null) {
            // Associazione nuova
            $verb = $verbSingular ? 'collegato' : 'collegati';
            $content = "Ticket {$ticketNumbers} {$verb} all'attività programmata #{$newSchedulingId}";

        } elseif ($oldSchedulingId != null && $newSchedulingId == null) {
            // Disconnessione
            $verb = $verbSingular ? 'scollegato' : 'scollegati';
            $content = "Ticket {$ticketNumbers} {$verb} dall'attività programmata #{$oldSchedulingId}";

        } elseif ($oldSchedulingId != null && $newSchedulingId != null) {
            // Cambio di associazione
            $verb = $verbSingular ? 'spostato' : 'spostati';
            $content = "Ticket {$ticketNumbers} {$verb} dall'attività programmata #{$oldSchedulingId} all'attività programmata #{$newSchedulingId}";
        }

        // Crea il log una sola volta
        $ticketLog = TicketLog::create([
            'user_id' => $userId,
            'content' => $content,
            'type' => 'scheduling',
            'show_to_user' => true,
        ]);

        // Collega tutti i ticket coinvolti al log
        $ticketsToAttach = $ticketIds; // Inizia con tutti i ticket dell'operazione
        if ($oldSchedulingTicket) {
            $ticketsToAttach[] = $oldSchedulingId;
        }
        if ($newSchedulingTicket) {
            $ticketsToAttach[] = $newSchedulingId;
        }

        // Rimuovi duplicati e collega
        $ticketsToAttach = array_unique($ticketsToAttach);
        $ticketLog->tickets()->syncWithoutDetaching($ticketsToAttach);
    }

    // Prende tutti i ticket collegati a questa attività programmata.
    public function getTicketsConnectedToScheduling(Ticket $ticket, Request $request)
    {
        $user = $request->user();
        $selectedCompanyId = $this->getSelectedCompanyId($user);

        if ($user['is_admin'] != 1 &&
            ! ($user['is_company_admin'] == 1 && $selectedCompanyId && $ticket->company_id == $selectedCompanyId)) {
            return response([
                'message' => 'Unauthorized',
            ], 401);
        }

        $connectedTickets = $ticket->schedulingSlaves;

        foreach ($connectedTickets as $connectedTicket) {
            $connectedTicket->setVisible([
                'id',
                'company_id',
                'stage_id',
                'description',
                'group_id',
                'created_at',
                'type_id',
                'source',
                'parent_ticket_id',
                'master_id',
                'scheduling_id',
                'grouping_id',
                'project_id',
            ]);
            $connectedTicket->user_full_name =
                $connectedTicket->user->is_admin == 1
                ? $this->supportUserDisplayName($connectedTicket->user, $user)
                : ($connectedTicket->user->surname
                    ? $connectedTicket->user->surname.' '.strtoupper(substr($connectedTicket->user->name, 0, 1)).'.'
                    : $connectedTicket->user->name
                );
            $connectedTicket->makeVisible(['user_full_name']);

            // Nome tipo ticket
            $ticketType = $connectedTicket->ticketType;
            $connectedTicket->ticket_type_name = $ticketType ? $ticketType->name : null;
            $connectedTicket->makeVisible(['ticket_type_name']);

            // Gestore (admin_user)
            $adminUser = $connectedTicket->adminUser;
            if ($adminUser) {
                $connectedTicket->admin_user_full_name = $adminUser->surname
                    ? $adminUser->surname.' '.strtoupper(substr($adminUser->name, 0, 1)).'.'
                    : $adminUser->name;
                $connectedTicket->makeVisible(['admin_user_full_name']);
            } else {
                $connectedTicket->admin_user_full_name = null;
                $connectedTicket->makeVisible(['admin_user_full_name']);
            }

            $referer = $connectedTicket->referer;
            if ($referer) {
                $connectedTicket->referer_full_name =
                    $referer->surname
                    ? $referer->surname.' '.strtoupper(substr($referer->name, 0, 1)).'.'
                    : $referer->name;
                $connectedTicket->makeVisible(['referer_full_name']);
            }
            $connectedTicket->ticket_type_name = $connectedTicket->ticketType ? $connectedTicket->ticketType->name : '';
            $connectedTicket->makeVisible(['ticket_type_name']);
        }

        return response([
            'connected_tickets' => $connectedTickets,
        ], 200);
    }

    public function getAvailableMainTickets(Ticket $ticket, Request $request)
    {
        if ($request->user()->is_admin != 1) {
            return response(['message' => 'Unauthorized'], 401);
        }

        $query = Ticket::query()
            ->where('is_main', true)
            ->where('id', '!=', $ticket->id)
            ->with(['company:id,name', 'ticketType:id,name', 'stage:id,name,admin_color']);

        if ($request->query('all') !== '1') {
            $query->where('company_id', $ticket->company_id);
        }

        return response(['main_tickets' => $query->orderByDesc('id')->get()], 200);
    }

    public function getMainTicketConnections(Ticket $ticket, Request $request)
    {
        if ($request->user()->is_admin != 1) {
            return response(['message' => 'Unauthorized'], 401);
        }

        $ticket->load([
            'mainTicket.company:id,name',
            'mainTicket.stage:id,name,admin_color',
            'mainTickets.company:id,name',
            'mainTickets.stage:id,name,admin_color',
            'ticketType:id,name',
        ]);

        return response([
            'main_ticket' => $ticket->main_id ? $ticket->mainTicket : null,
            'connected_tickets' => $ticket->is_main ? $ticket->mainTickets : [],
            'is_main' => (bool) $ticket->is_main,
        ], 200);
    }

    public function getMainAccessCompanies(Ticket $ticket, Request $request)
    {
        if ($request->user()->is_admin != 1) {
            return response(['message' => 'Unauthorized'], 401);
        }

        if (! $ticket->is_main) {
            return response(['message' => 'Il ticket non è principale.'], 400);
        }

        return response([
            'companies' => \App\Models\Company::query()
                ->whereIn('id', $ticket->mainTickets()->select('company_id')->distinct())
                ->where('id', '!=', $ticket->company_id)
                ->orderBy('name')
                ->get(['id', 'name']),
            'enabled_company_ids' => $ticket->mainAccessCompanies()->pluck('companies.id'),
        ], 200);
    }

    public function updateMainAccessCompanies(Ticket $ticket, Request $request)
    {
        if ($request->user()->is_admin != 1) {
            return response(['message' => 'Unauthorized'], 401);
        }

        if (! $ticket->is_main) {
            return response(['message' => 'Il ticket non è principale.'], 400);
        }

        $fields = $request->validate([
            'company_ids' => ['present', 'array'],
            'company_ids.*' => ['integer', 'exists:companies,id'],
        ]);

        $companyIds = array_values(array_unique(array_map('intval', $fields['company_ids'])));
        $companyIds = array_values(array_diff($companyIds, [$ticket->company_id]));
        $ticket->mainAccessCompanies()->sync($companyIds);

        return response([
            'enabled_company_ids' => $ticket->mainAccessCompanies()->pluck('companies.id'),
        ], 200);
    }

    public function showMainTicketForCompanyAdmin(Ticket $ticket, Request $request)
    {
        $user = $request->user();

        if (! $this->canAccessMainTicket($user, $ticket)) {
            return response(['message' => 'Unauthorized'], 401);
        }

        $ticket->load([
            'ticketType.category',
            'company:id,name,logo_url',
            'user:id,name,surname,email,is_admin',
            'stage:id,name,description,admin_color,user_color,is_sla_pause,system_key',
            'files',
        ]);
        $this->maskSupportUserIfNeeded($user, $ticket);
        $this->addVirtualFields($ticket, $user);

        return response(['ticket' => $ticket, 'from' => time()], 200);
    }

    public function getUserMainTicketConnections(Ticket $ticket, Request $request)
    {
        $user = $request->user();

        $canViewTicketConnections = $ticket->is_main
            ? $this->canAccessMainTicket($user, $ticket)
            : $this->userBelongsToAnyTicketCompany($user, $ticket);

        if (! $user->is_company_admin || ! $canViewTicketConnections) {
            return response(['message' => 'Unauthorized'], 401);
        }

        $companyIds = $user->companies()->pluck('companies.id');
        $mainTicket = $ticket->mainTicket;
        $canSeeMain = $mainTicket && $this->canAccessMainTicket($user, $mainTicket);
        if ($canSeeMain) {
            $mainTicket->setAttribute(
                'open_with_main_ticket_path',
                ! $user->companies()->whereKey($mainTicket->company_id)->exists()
            );
        }
        $visibleMainTickets = $ticket->is_main
            ? $ticket->mainTickets()->whereIn('company_id', $companyIds)->with(['company:id,name', 'stage:id,name,user_color'])->get()
            : collect();

        return response([
            'main_ticket' => $canSeeMain ? $mainTicket->load(['company:id,name', 'stage:id,name,user_color']) : null,
            'connected_tickets' => $visibleMainTickets,
        ], 200);
    }

    public function makeMain(Ticket $ticket, Request $request)
    {
        if ($request->user()->is_admin != 1) {
            return response(['message' => 'Unauthorized'], 401);
        }
        if ($ticket->is_main || $ticket->mainTickets()->exists()) {
            return response(['message' => 'Questo ticket è già principale o ha ticket associati.'], 400);
        }
        if ($ticket->main_id) {
            return response(['message' => "Rimuovi prima l'associazione al ticket principale."], 400);
        }

        $ticket->update(['is_main' => true]);

        return response(['ticket' => $ticket->fresh()], 200);
    }

    public function removeMain(Ticket $ticket, Request $request)
    {
        if ($request->user()->is_admin != 1) {
            return response(['message' => 'Unauthorized'], 401);
        }
        if (! $ticket->is_main) {
            return response(['message' => 'Questo ticket non è principale.'], 400);
        }

        $disassociatedCount = $ticket->mainTickets()->count();
        DB::transaction(function () use ($ticket) {
            $ticket->mainTickets()->update(['main_id' => null]);
            $ticket->mainAccessCompanies()->detach();
            $ticket->update(['is_main' => false]);
        });

        return response(['ticket' => $ticket->fresh(), 'disassociated_count' => $disassociatedCount], 200);
    }

    public function connectToMain(Ticket $ticket, Request $request)
    {
        if ($request->user()->is_admin != 1) {
            return response(['message' => 'Unauthorized'], 401);
        }
        $fields = $request->validate(['main_id' => ['required', 'integer']]);
        $mainTicket = Ticket::find($fields['main_id']);

        if ($mainTicket && $mainTicket->id === $ticket->id) {
            return response(['message' => 'Un ticket non può essere associato a se stesso.'], 400);
        }
        if (! $mainTicket || ! $mainTicket->is_main) {
            return response(['message' => 'Ticket principale non trovato.'], 404);
        }
        if ($ticket->is_main) {
            return response(['message' => 'Un ticket principale non può essere associato a un altro ticket principale.'], 400);
        }

        $ticket->update(['main_id' => $mainTicket->id]);

        return response(['ticket' => $ticket->fresh(), 'main_ticket' => $mainTicket], 200);
    }

    public function removeMainConnection(Ticket $ticket, Request $request)
    {
        if ($request->user()->is_admin != 1) {
            return response(['message' => 'Unauthorized'], 401);
        }
        if (! $ticket->main_id) {
            return response(['message' => 'Questo ticket non è associato a un ticket principale.'], 400);
        }

        $mainTicketId = $ticket->main_id;
        $ticketCompanyId = $ticket->company_id;
        $ticket->update(['main_id' => null]);

        $mainTicket = Ticket::find($mainTicketId);
        if ($mainTicket && ! $mainTicket->mainTickets()->where('company_id', $ticketCompanyId)->exists()) {
            $mainTicket->mainAccessCompanies()->detach($ticketCompanyId);
        }

        return response(['ticket' => $ticket->fresh()], 200);
    }

    // Prende i dati di riepilogo dell'attività programmata
    public function getSchedulingTicketRecapData(Ticket $ticket, Request $request)
    {
        $user = $request->user();

        if ($user['is_admin'] != 1) {
            return response([
                'message' => 'Unauthorized',
            ], 401);
        }

        if ($ticket->ticketType->is_scheduling != 1) {
            return response([
                'message' => 'This is not a scheduling ticket.',
            ], 400);
        }

        $closedStageId = TicketStage::where('system_key', 'closed')->value('id');

        // Recupera tutti i ticket collegati a questa attività programmata
        $schedulingSlaves = $ticket->schedulingSlaves;

        // Conteggio totale
        $totalCount = $schedulingSlaves->count();

        // Separa aperti e chiusi
        $closedSlaves = $schedulingSlaves->where('stage_id', $closedStageId);
        $openSlaves = $schedulingSlaves->where('stage_id', '!=', $closedStageId);

        $closedCount = $closedSlaves->count();
        $openCount = $openSlaves->count();

        // Tempo totale dei ticket chiusi
        $totalClosedProcessingTime = $closedSlaves->sum('actual_processing_time') ?? 0;

        // Tempo totale dei ticket ancora aperti (tempo parziale)
        $totalOpenProcessingTime = $openSlaves->sum('actual_processing_time') ?? 0;

        $recapData = [
            'scheduled_duration' => $ticket->scheduled_duration,
            'total_slaves_count' => $totalCount,
            'closed_slaves_count' => $closedCount,
            'open_slaves_count' => $openCount,
            'total_closed_processing_time' => $totalClosedProcessingTime,
            'total_open_processing_time' => $totalOpenProcessingTime,
            'total_processing_time' => $totalClosedProcessingTime + $totalOpenProcessingTime,
            'scheduling_ticket_processing_time' => $ticket->actual_processing_time ?? 0,
        ];

        return response([
            'recap_data' => $recapData,
        ], 200);

    }

    public function updateProject(Ticket $ticket, Request $request)
    {
        $user = $request->user();

        if ($user['is_admin'] != 1) {
            return response([
                'message' => 'Unauthorized',
            ], 401);
        }

        if ($ticket->ticketType->is_project != 1) {
            return response([
                'message' => 'This is not a project ticket.',
            ], 400);
        }

        $fields = $request->validate([
            'project_name' => 'required|string|max:255',
            'project_start' => 'required|date',
            'project_end' => 'required|date|after_or_equal:project_start',
            'project_expected_duration' => 'required|integer|min:120',
        ]);

        // Salva i valori precedenti per il log
        $previousName = $ticket->project_name;
        $previousStartDateText = $ticket->project_start ? date('d/m/Y', strtotime($ticket->project_start)) : 'N/A';
        $previousEndDateText = $ticket->project_end ? date('d/m/Y', strtotime($ticket->project_end)) : 'N/A';
        $previousDuration = $ticket->project_expected_duration ?? 0;

        // Aggiorna tutti i campi del progetto
        $ticket->update($fields);

        // Prepara il messaggio di log con le modifiche
        $changes = [];

        if ($previousName !== $fields['project_name']) {
            $changes[] = 'Nome: "'.$previousName.'" -> "'.$fields['project_name'].'"';
        }

        $newStartDateText = date('d/m/Y', strtotime($ticket->project_start));
        $newEndDateText = date('d/m/Y', strtotime($ticket->project_end));

        if ($previousStartDateText !== $newStartDateText || $previousEndDateText !== $newEndDateText) {
            $changes[] = 'Date: '.$previousStartDateText.' - '.$previousEndDateText.' -> '.$newStartDateText.' - '.$newEndDateText;
        }

        if ($previousDuration !== $fields['project_expected_duration']) {
            $prevHours = floor($previousDuration / 60);
            $prevMinutes = $previousDuration % 60;
            $newHours = floor($fields['project_expected_duration'] / 60);
            $newMinutes = $fields['project_expected_duration'] % 60;
            $changes[] = 'Durata prevista: '.$prevHours.'h '.$prevMinutes.'m -> '.$newHours.'h '.$newMinutes.'m';
        }

        $logContent = 'Progetto aggiornato. '.implode('; ', $changes);

        $update = TicketStatusUpdate::create([
            'ticket_id' => $ticket->id,
            'user_id' => $user->id,
            'content' => $logContent,
            'type' => 'project_update',
        ]);

        // Invalida la cache per chi ha creato il ticket e per i referenti
        $ticket->invalidateCache();

        dispatch(new SendUpdateEmail($update));

        return response([
            'ticket' => $ticket,
        ], 200);
    }

    // Progetti disponibili per il ticket (tra cui scegliere per collegarlo)
    public function getAvailableProjectTickets(Ticket $ticket, Request $request)
    {
        $user = $request->user();

        if ($user['is_admin'] != 1) {
            return response([
                'message' => 'Unauthorized',
            ], 401);
        }

        if ($ticket->ticketType->is_project == 1) {
            return response([
                'message' => 'This is a project ticket. Project tickets cannot be connected to other project tickets.',
            ], 400);
        }
        if ($ticket->ticketType->scheduling_id != null) {
            return response([
                'message' => 'This is already connected to a scheduling ticket. A ticket can only be connected to a scheduling ticket or a project ticket. Not both.',
            ], 400);
        }

        $projectTickets = Ticket::whereHas('ticketType', function ($query) {
            $query->where('is_project', true);
        })->where('company_id', $ticket->company_id)
            ->where('id', '!=', $ticket->id)
            ->get();

        $projectTickets->each(function ($projectTicket) use ($user) {
            $projectTicket->user_full_name =
                $projectTicket->user->is_admin == 1
                ? $this->supportUserDisplayName($projectTicket->user, $user)
                : ($projectTicket->user->surname
                    ? $projectTicket->user->surname.' '.strtoupper(substr($projectTicket->user->name, 0, 1)).'.'
                    : $projectTicket->user->name
                );
            $projectTicket->makeVisible(['user_full_name']);

            // Nome tipo ticket
            $ticketType = $projectTicket->ticketType;
            $projectTicket->ticket_type_name = $ticketType ? $ticketType->name : null;
            $projectTicket->makeVisible(['ticket_type_name']);

            // Gestore (admin_user)
            $adminUser = $projectTicket->adminUser;
            if ($adminUser) {
                $projectTicket->admin_user_full_name = $adminUser->surname
                    ? $adminUser->surname.' '.strtoupper(substr($adminUser->name, 0, 1)).'.'
                    : $adminUser->name;
                $projectTicket->makeVisible(['admin_user_full_name']);
            } else {
                $projectTicket->admin_user_full_name = null;
                $projectTicket->makeVisible(['admin_user_full_name']);
            }

            $referer = $projectTicket->referer;
            if ($referer) {
                $projectTicket->referer_full_name =
                    $referer->surname
                    ? $referer->surname.' '.strtoupper(substr($referer->name, 0, 1)).'.'
                    : $referer->name;
                $projectTicket->makeVisible(['referer_full_name']);
            }
        });

        return response([
            'available_project_tickets' => $projectTickets,
        ], 200);
    }

    // Gestisce il collegamento di un ticket ad un progetto
    public function connectToProjectTicket(Ticket $ticket, Request $request)
    {
        $user = $request->user();

        if ($user['is_admin'] != 1) {
            return response([
                'message' => 'Unauthorized',
            ], 401);
        }

        if ($ticket->ticketType->is_project == 1) {
            return response([
                'message' => 'Cannot connect a project ticket to another project ticket.',
            ], 400);
        }
        if ($ticket->ticketType->is_scheduling == 1) {
            return response([
                'message' => 'This ticket is a scheduling ticket. A scheduling ticket cannot be connected to a project.',
            ], 400);
        }
        if ($ticket->scheduling_id != null) {
            return response([
                'message' => 'This is already connected to a scheduling ticket. A ticket can only be connected to a project or a scheduling ticket. Not both.',
            ], 400);
        }

        $fields = $request->validate([
            'project_id' => 'required|int',
        ]);

        $projectTicket = Ticket::where('id', $fields['project_id'])->whereHas('ticketType', function ($query) {
            $query->where('is_project', true);
        })->first();

        if (! $projectTicket) {
            return response([
                'message' => 'Project not found.',
            ], 404);
        }

        if ($ticket->project_id == $projectTicket->id) {
            return response([
                'message' => 'This ticket is already connected to the selected project.',
            ], 400);
        }

        DB::beginTransaction();

        try {
            $warning = '';

            $oldProjectId = $ticket->project_id;

            // Inizializza l'array per tracciare i ticket da loggare, solo se oldProjectId non è null
            $ticketIdsByProjectId = [];
            if ($oldProjectId !== null) {
                $ticketIdsByProjectId[$oldProjectId] = [$ticket->id];
            }

            // Assegna il ticket al progetto
            $ticket->update(['project_id' => $projectTicket->id]);

            // Se il ticket è un master (operazione strutturata), assegna anche tutti i suoi slave
            if ($ticket->ticketType->is_master == 1) {
                $slaveTickets = $ticket->slaves; // Dell'operazione strutturata
                $slaveCount = $slaveTickets->count();

                if ($slaveCount > 0) {
                    // Raggruppa gli slave per project_id corrente
                    $slavesByProjectId = $slaveTickets->groupBy('project_id');
                    $slavesUpdated = false;

                    foreach ($slavesByProjectId as $currentProjectId => $slavesGroup) {
                        $slaveIds = $slavesGroup->pluck('id')->toArray();
                        $hasChanges = false;

                        // Aggiorna tutti gli slave di questo gruppo al nuovo project
                        foreach ($slavesGroup as $slaveTicket) {
                            if ($slaveTicket->project_id != $projectTicket->id) {
                                $slaveTicket->update(['project_id' => $projectTicket->id]);
                                $slavesUpdated = true;
                                $hasChanges = true;
                            }
                        }

                        // Crea un log per questo gruppo di slave (se almeno uno è stato modificato)
                        if ($hasChanges) {
                            // Assicurati che la chiave esista nell'array prima di fare il merge
                            if (! isset($ticketIdsByProjectId[$currentProjectId])) {
                                $ticketIdsByProjectId[$currentProjectId] = [];
                            }
                            $ticketIdsByProjectId[$currentProjectId] = array_merge($ticketIdsByProjectId[$currentProjectId], $slaveIds);
                        }
                    }

                    if ($slavesUpdated) {
                        $warning .= "Attenzione: Questo è un tipo operazione strutturata. Sono stati collegati automaticamente anche i {$slaveCount} ticket associati. ";
                    }
                }
            }

            // Se il ticket ha un master, rimuovi l'associazione del master al progetto precedente, perchè uno dei figli non è più associato a quel progetto. Il master può essere associato solo se tutti i figli sono associati allo stesso progetto
            if ($ticket->master_id != null) {
                $masterTicket = Ticket::find($ticket->master_id);
                if ($masterTicket) {
                    // Se tutti i figli del master sono ora associati allo stesso progetto, associa anche il master a quel progetto.
                    $allSlaves = $masterTicket->slaves;
                    $allSlavesAssociatedToSameProject = true;
                    foreach ($allSlaves as $slave) {
                        if ($slave->project_id != $projectTicket->id) {
                            $allSlavesAssociatedToSameProject = false;
                            break;
                        }
                    }

                    if ($allSlavesAssociatedToSameProject) {
                        $oldMasterProjectId = $masterTicket->project_id;
                        $masterTicket->update(['project_id' => $projectTicket->id]);

                        // Assicurati che la chiave esista nell'array prima di fare il merge
                        if ($oldMasterProjectId !== null) {
                            if (! isset($ticketIdsByProjectId[$oldMasterProjectId])) {
                                $ticketIdsByProjectId[$oldMasterProjectId] = [];
                            }
                            $ticketIdsByProjectId[$oldMasterProjectId] = array_merge($ticketIdsByProjectId[$oldMasterProjectId], [$masterTicket->id]);
                        }

                        $warning .= "Attenzione: Questo ticket è associato ad un'operazione strutturata. Poiché tutti i ticket associati sono collegati allo stesso progetto, anche l'operazione strutturata è stata collegata automaticamente a tale progetto. ";
                    }

                    // Questa operazione va dopo il controllo di sugli slave, per motivi di log. (se è entrato nel blocco precedente usa quel log, altrimenti usa questo)
                    // Se il master è associato a un progetto diverso da quello appena assegnato al figlio, rimuovi l'associazione del master.
                    if ($masterTicket->project_id != null && $masterTicket->project_id != $projectTicket->id) {
                        $oldMasterProjectId = $masterTicket->project_id;
                        $masterTicket->update(['project_id' => null]);
                        $this->createEditProjectLog($oldMasterProjectId, null, [$masterTicket->id], $user->id);
                        $warning .= "Attenzione: Questo ticket è associato ad un'operazione strutturata. L'operazione strutturata è stata rimossa dal progetto a cui era associata in precedenza. ";
                    }
                }

            }

            foreach ($ticketIdsByProjectId as $projectId => $ticketIds) {
                // Crea un log per ogni project id coinvolto (solo se projectId non è null)
                if ($projectId !== null) {
                    $this->createEditProjectLog($projectId, $projectTicket->id, $ticketIds, $user->id);
                }
            }

            // Se il ticket principale non aveva un progetto precedente, crea un log per la nuova associazione
            if ($oldProjectId === null) {
                $this->createEditProjectLog(null, $projectTicket->id, [$ticket->id], $user->id);
            }

            DB::commit();

            return response([
                'ticket' => $ticket,
                'warning' => $warning ?? null,
            ], 200);
        } catch (\Exception $e) {
            DB::rollBack();

            return response([
                'message' => 'Errore durante il collegamento al progetto: '.$e->getMessage(),
            ], 500);
        }
    }

    // Rimuove il collegamento al progetto
    public function removeProjectConnection(Ticket $ticket, Request $request)
    {
        $user = $request->user();

        if ($user['is_admin'] != 1) {
            return response([
                'message' => 'Unauthorized',
            ], 401);
        }

        if ($ticket->project_id == null) {
            return response([
                'message' => 'This ticket is not connected to any project.',
            ], 400);
        }

        DB::beginTransaction();

        try {
            $warning = '';
            $oldProjectId = $ticket->project_id;

            // Rimuovi l'associazione al progetto
            $ticket->update(['project_id' => null]);

            $ticketIdsByProjectId = [$oldProjectId => [$ticket->id]];

            // Se il ticket ha un master, scollega il master dal progetto.
            if ($ticket->master_id != null) {
                $masterTicket = Ticket::find($ticket->master_id);
                if ($masterTicket && $masterTicket->project_id != null) {
                    $ticketIdsByProjectId[$masterTicket->project_id][] = $masterTicket->id;
                    $masterTicket->update(['project_id' => null]);
                    $warning .= "Attenzione: Questo ticket è associato ad un'operazione strutturata. L'operazione strutturata è stata rimossa dal progetto a cui era associata in precedenza.";
                }
            }

            foreach ($ticketIdsByProjectId as $projectId => $ticketIds) {
                // Crea uno o due log in base a se il master era associato o no alla stessa attività (dovrebbe esserlo)
                $this->createEditProjectLog($projectId, null, $ticketIds, $user->id);
            }

            // Se il ticket è un master non si deve fare altro, perchè gli slave possono essere associati singolarmente anche ad attività diverse.

            DB::commit();

            return response([
                'ticket' => $ticket,
                'warning' => $warning ?? null,
            ], 200);
        } catch (\Exception $e) {
            DB::rollBack();

            return response([
                'message' => 'Errore durante la rimozione del collegamento all\'attività programmata: '.$e->getMessage(),
            ], 500);
        }
    }

    // Gestisce i log di modifica del progetto per uno o più ticket
    private function createEditProjectLog($oldProjectId, $newProjectId, array $ticketIds, $userId)
    {
        $tickets = Ticket::whereIn('id', $ticketIds)->get();
        if ($tickets->isEmpty()) {
            return;
        }

        // Se non ci sono cambiamenti, non fare nulla
        if ($oldProjectId == $newProjectId) {
            return;
        }

        // Recupera i ticket di scheduling coinvolti
        $oldProjectTicket = $oldProjectId ? Ticket::find($oldProjectId) : null;
        $newProjectTicket = $newProjectId ? Ticket::find($newProjectId) : null;

        // Prepara i messaggi usando il plurale appropriato
        $ticketCount = count($ticketIds);
        $ticketNumbers = '#'.implode(', #', $ticketIds);
        $verbSingular = $ticketCount === 1;

        // Determina il tipo di operazione e genera il contenuto del log
        $content = '';

        if ($oldProjectId == null && $newProjectId != null) {
            // Associazione nuova
            $verb = $verbSingular ? 'collegato' : 'collegati';
            $content = "Ticket {$ticketNumbers} {$verb} al progetto #{$newProjectId}";

        } elseif ($oldProjectId != null && $newProjectId == null) {
            // Disconnessione
            $verb = $verbSingular ? 'scollegato' : 'scollegati';
            $content = "Ticket {$ticketNumbers} {$verb} dal progetto #{$oldProjectId}";

        } elseif ($oldProjectId != null && $newProjectId != null) {
            // Cambio di associazione
            $verb = $verbSingular ? 'spostato' : 'spostati';
            $content = "Ticket {$ticketNumbers} {$verb} dal progetto #{$oldProjectId} al progetto #{$newProjectId}";
        }

        // Crea il log una sola volta
        $ticketLog = TicketLog::create([
            'user_id' => $userId,
            'content' => $content,
            'type' => 'project',
            'show_to_user' => true,
        ]);

        // Collega tutti i ticket coinvolti al log
        $ticketsToAttach = $ticketIds; // Inizia con tutti i ticket dell'operazione
        if ($oldProjectTicket) {
            $ticketsToAttach[] = $oldProjectId;
        }
        if ($newProjectTicket) {
            $ticketsToAttach[] = $newProjectId;
        }

        // Rimuovi duplicati e collega
        $ticketsToAttach = array_unique($ticketsToAttach);
        $ticketLog->tickets()->syncWithoutDetaching($ticketsToAttach);
    }

    // Prende tutti i ticket collegati a questo progetto.
    public function getTicketsConnectedToProject(Ticket $ticket, Request $request)
    {
        $user = $request->user();
        $selectedCompanyId = $this->getSelectedCompanyId($user);

        if ($user['is_admin'] != 1 &&
            ! ($user['is_company_admin'] == 1 && $selectedCompanyId && $ticket->company_id == $selectedCompanyId)) {
            return response([
                'message' => 'Unauthorized',
            ], 401);
        }

        $projectConnectedTickets = $ticket->projectTickets;

        foreach ($projectConnectedTickets as $connectedTicket) {
            $connectedTicket->setVisible([
                'id',
                'company_id',
                'stage_id',
                'description',
                'group_id',
                'created_at',
                'type_id',
                'source',
                'parent_ticket_id',
                'master_id',
                'scheduling_id',
                'grouping_id',
                'project_id',
            ]);
            $connectedTicket->user_full_name =
                $connectedTicket->user->is_admin == 1
                ? $this->supportUserDisplayName($connectedTicket->user, $user)
                : ($connectedTicket->user->surname
                    ? $connectedTicket->user->surname.' '.strtoupper(substr($connectedTicket->user->name, 0, 1)).'.'
                    : $connectedTicket->user->name
                );
            $connectedTicket->makeVisible(['user_full_name']);

            // Nome tipo ticket
            $ticketType = $connectedTicket->ticketType;
            $connectedTicket->ticket_type_name = $ticketType ? $ticketType->name : null;
            $connectedTicket->makeVisible(['ticket_type_name']);

            // Gestore (admin_user)
            $adminUser = $connectedTicket->adminUser;
            if ($adminUser) {
                $connectedTicket->admin_user_full_name = $adminUser->surname
                    ? $adminUser->surname.' '.strtoupper(substr($adminUser->name, 0, 1)).'.'
                    : $adminUser->name;
                $connectedTicket->makeVisible(['admin_user_full_name']);
            } else {
                $connectedTicket->admin_user_full_name = null;
                $connectedTicket->makeVisible(['admin_user_full_name']);
            }

            $referer = $connectedTicket->referer;
            if ($referer) {
                $connectedTicket->referer_full_name =
                    $referer->surname
                    ? $referer->surname.' '.strtoupper(substr($referer->name, 0, 1)).'.'
                    : $referer->name;
                $connectedTicket->makeVisible(['referer_full_name']);
            }
            $connectedTicket->ticket_type_name = $connectedTicket->ticketType ? $connectedTicket->ticketType->name : '';
            $connectedTicket->makeVisible(['ticket_type_name']);
        }

        return response([
            'connected_tickets' => $projectConnectedTickets,
        ], 200);
    }

    // Prende i dati di riepilogo del progetto
    public function getProjectTicketRecapData(Ticket $ticket, Request $request)
    {
        $user = $request->user();

        if ($user['is_admin'] != 1) {
            return response([
                'message' => 'Unauthorized',
            ], 401);
        }

        if ($ticket->ticketType->is_project != 1) {
            return response([
                'message' => 'This is not a project ticket.',
            ], 400);
        }

        $closedStageId = TicketStage::where('system_key', 'closed')->value('id');

        // Recupera tutti i ticket collegati a questo progetto
        $projectTickets = $ticket->projectTickets;

        // Conteggio totale
        $totalCount = $projectTickets->count();

        // Separa aperti e chiusi
        $closedProjectTickets = $projectTickets->where('stage_id', $closedStageId);
        $openProjectTickets = $projectTickets->where('stage_id', '!=', $closedStageId);

        $closedCount = $closedProjectTickets->count();
        $openCount = $openProjectTickets->count();

        // Tempo totale dei ticket chiusi
        $totalClosedProcessingTime = $closedProjectTickets->sum('actual_processing_time') ?? 0;

        // Tempo totale dei ticket ancora aperti (tempo parziale)
        $totalOpenProcessingTime = $openProjectTickets->sum('actual_processing_time') ?? 0;

        $recapData = [
            'project_expected_duration' => $ticket->project_expected_duration,
            'total_slaves_count' => $totalCount,
            'closed_slaves_count' => $closedCount,
            'open_slaves_count' => $openCount,
            'total_closed_processing_time' => $totalClosedProcessingTime,
            'total_open_processing_time' => $totalOpenProcessingTime,
            'total_processing_time' => $totalClosedProcessingTime + $totalOpenProcessingTime,
            // 'project_ticket_processing_time' => $ticket->actual_processing_time ?? 0, // Il tempo effettivo dei progetti è la somma dei tempi dei ticket collegati.
        ];

        return response([
            'recap_data' => $recapData,
        ], 200);

    }

    public function report(Ticket $ticket, Request $request)
    {
        $user = $request->user();
        TicketReportAccess::authorizeCompany($user, $ticket->company_id);

        //? Webform

        $webform_data = (object) json_decode($ticket->messages()->first()?->message ?? 'null');

        if (isset($webform_data->office)) {
            $companyForOffice = $ticket->company;
            if (method_exists($user, 'selectedCompany')) {
                $userSelectedCompany = $user->selectedCompany();
                $companyForOffice = $userSelectedCompany ?: $companyForOffice;
            }
            $office = $companyForOffice ? $companyForOffice->offices()->where('id', $webform_data->office)->first() : null;
            $webform_data->office = $office ? $office->name : null;
        } else {
            $webform_data->office = null;
        }

        if (isset($webform_data->referer)) {
            $referer = User::find($webform_data->referer);
            $webform_data->referer = $referer ? $referer->name.' '.$referer->surname : null;
        }

        if (isset($webform_data->referer_it)) {
            $referer_it = User::find($webform_data->referer_it);
            $webform_data->referer_it = $referer_it ? $referer_it->name.' '.$referer_it->surname : null;
        }

        $hardwareFields = $ticket->ticketType->typeFormField()->where('field_type', 'hardware')->pluck('field_label')->map(function ($field) {
            return strtolower($field);
        })->toArray();

        if (isset($webform_data)) {
            foreach ($webform_data as $key => $value) {
                if (in_array(strtolower($key), $hardwareFields)) {
                    // value è un array di id
                    foreach ($value as $index => $hardware_id) {
                        // Non è detto che l'hardware esista ancora. Se esiste si aggiungono gli altri valori
                        $hardware = $ticket->hardware()->where('hardware_id', $hardware_id)->first();
                        if ($hardware) {
                            $webform_data->$key[$index] = $hardware->id.' ('.$hardware->make.' '
                                .$hardware->model.' '.$hardware->serial_number
                                .($hardware->company_asset_number ? ' '.$hardware->company_asset_number : '')
                                .($hardware->support_label ? ' '.$hardware->support_label : '')
                                .')';
                        } else {
                            $webform_data->$key[$index] = $webform_data->$key[$index].' (assente)';
                        }
                    }
                }
            }
        }

        $ticket->ticketType->category = $ticket->ticketType->category->get();

        //? Avanzamento

        $avanzamento = [
            'attesa' => 0,
            'assegnato' => 0,
            'in_corso' => 0,
        ];

        // SE SI VUOLE USARE QUESTO CONTEGGIO VA RIVISTO IL METODO DI LOG DEI CAMBI DI STATO, PERCHÈ I NOMI SARANNO MODIFICABILI A PIACERE,
        // QUINDI NON SI PUÒ RICERCARE LA PAROLA NEL TESTO MA SERVE O UN CAMPO IN PIÙ O UNA TABELLA A PARTE.
        // HO AGGIUNTO I CAMPI NECESSARI NEGLI STATUS UPDATE, MA NON HO MODIFICATO IL CODICE CHE CREA GLI UPDATE (SIA MANUALI CHE AUTOMATICI).
        // POI SERVE IL CODICE RETROCOMPATIBILE PER I VECCHI TICKET O UNA MIGGRAZIONE CHE MODIFICHI GLI UPDATE ESISTENTI AGGIUNGENDO IL NUOVO CAMPO.
        // foreach ($ticket->statusUpdates as $update) {
        //     if ($update->type == 'status') {

        //         if (strpos($update->content, 'In attesa') !== false) {
        //             $avanzamento['attesa']++;
        //         }
        //         if (
        //             (strpos($update->content, 'Assegnato') !== false) || (strpos($update->content, 'assegnato') !== false)
        //         ) {
        //             $avanzamento['assegnato']++;
        //         }
        //         if (strpos($update->content, 'In corso') !== false) {
        //             $avanzamento['in_corso']++;
        //         }
        //     }
        // }

        //? Chiusura

        $closingMessage = $this->reportClosingMessage($ticket);

        $ticket->ticket_type = $ticket->ticketType ?? null;

        // ? Categoria

        $ticket['category'] = $ticket->ticketType->category()->first();

        // Nasconde i dati per gli admin se l'utente non è admin
        if ($user['is_admin'] != 1) {
            $ticket->setRelation('status_updates', null);
            $ticket->makeHidden(['admin_user_id', 'group_id', 'priority', 'actual_processing_time']);
        }

        $ticket['is_form_correct'] = $ticket->is_form_correct !== null ? $ticket->is_form_correct : 2;

        // ? Messaggi

        $ticket['messages'] = $ticket->messages()->with('user')->get();
        $author = $ticket->user()->first();
        if ($author->is_admin == 1) {
            $ticket['opened_by'] = 'Supporto';
        } else {
            $ticket['opened_by'] = $author->name.' '.$author->surname;
        }

        return response([
            'data' => $ticket,
            'webform_data' => $webform_data,
            'status_updates' => $avanzamento,
            'closing_messages' => $closingMessage['message'],
            'closing_message' => $closingMessage,
            'ticket_links' => $user->is_admin ? $this->visibleParentLinks($ticket, $user) : null,
            'isadmin' => $user['is_admin'],
        ], 200);
    }

    public function batchReport(Request $request)
    {
        $user = $request->user();
        $request->validate([
            'company_id' => 'required|integer|min:1',
            'from' => 'required|date_format:Y-m-d',
            'to' => 'required|date_format:Y-m-d|after_or_equal:from',
            'type_filter' => 'nullable|in:all,request,incident',
        ]);
        TicketReportAccess::authorizeCompany($user, (int) $request->company_id);

        if ($request->useCache) {
            if ($user['is_admin'] == 1) {
                $cacheKey = 'admin_batch_report_'.$request->company_id.'_'.$request->from.'_'.$request->to.'_'.$request->type_filter;
            } else {
                $cacheKey = 'user_batch_report_'.$request->company_id.'_'.$request->from.'_'.$request->to.'_'.$request->type_filter;
            }

            if (Cache::has($cacheKey)) {
                $tickets_data = Cache::get($cacheKey);

                return response([
                    'data' => $tickets_data,
                ], 200);
            }
        }

        // Ticket che non sono ancora stati chiusi nel periodo selezionato

        // ignora i ticket creati dopo $request->to, escludi quelli con created_at dopo il to ,e quelli chiusi prima di $request->from

        $queryTo = \Carbon\Carbon::parse($request->to)->endOfDay()->toDateTimeString();

        $tickets = Ticket::where('company_id', $request->company_id)
            ->where('created_at', '<=', $queryTo)
            ->where('description', 'NOT LIKE', 'Ticket importato%')
            ->whereDoesntHave('statusUpdates', function ($query) use ($request) {
                $query->where('type', 'closing')
                    ->where('created_at', '<=', $request->from);
            })
            ->get();

        $filter = $request->type_filter ?? 'all';

        $tickets_data = [];

        foreach ($tickets as $ticket) {

            $ticket['category'] = $ticket->ticketType->category()->first();

            if (
                $filter == 'all' ||
                ($filter == 'request' && $ticket['category']['is_request'] == 1) ||
                ($filter == 'incident' && $ticket['category']['is_problem'] == 1)
            ) {

                if (! $ticket->messages()->first()) {
                    continue;
                }

                $webform_data = json_decode($ticket->messages()->first()->message);

                if (! $webform_data) {
                    continue;
                }

                if (isset($webform_data->office)) {
                    $office = $ticket->company->offices()->where('id', $webform_data->office)->first();
                    $webform_data->office = $office ? $office->name : null;
                } else {
                    $webform_data->office = null;
                }

                if (isset($webform_data->referer)) {
                    $referer = User::find($webform_data->referer);
                    $webform_data->referer = $referer ? $referer->name.' '.$referer->surname : null;
                }

                if (isset($webform_data->referer_it)) {
                    $referer_it = User::find($webform_data->referer_it);
                    $webform_data->referer_it = $referer_it ? $referer_it->name.' '.$referer_it->surname : null;
                }

                $hardwareFields = $ticket->ticketType->typeFormField()->where('field_type', 'hardware')->pluck('field_label')->map(function ($field) {
                    return strtolower($field);
                })->toArray();

                if (isset($webform_data)) {
                    foreach ($webform_data as $key => $value) {
                        if (in_array(strtolower($key), $hardwareFields)) {
                            // value è un array di id
                            foreach ($value as $index => $hardware_id) {
                                // Non è detto che l'hardware esista ancora. Se esiste si aggiungono gli altri valori
                                $hardware = $ticket->hardware()->where('hardware_id', $hardware_id)->first();
                                if ($hardware) {
                                    $webform_data->$key[$index] = $hardware->id.' ('.$hardware->make.' '
                                        .$hardware->model.' '.$hardware->serial_number
                                        .($hardware->company_asset_number ? ' '.$hardware->company_asset_number : '')
                                        .($hardware->support_label ? ' '.$hardware->support_label : '')
                                        .')';
                                } else {
                                    $webform_data->$key[$index] = $webform_data->$key[$index].' (assente)';
                                }
                            }
                        }
                    }
                }

                //? Avanzamento

                $avanzamento = [
                    'attesa' => 0,
                    'assegnato' => 0,
                    'in_corso' => 0,
                ];

                // COME DETTO NELLA FUNZIONE REPORT,
                // SE SI VUOLE USARE QUESTO CONTEGGIO VA RIVISTO IL METODO DI LOG DEI CAMBI DI STATO, PERCHÈ I NOMI SARANNO MODIFICABILI A PIACERE,
                // QUINDI NON SI PUÒ RICERCARE LA PAROLA NEL TESTO MA SERVE O UN CAMPO IN PIÙ O UNA TABELLA A PARTE.
                // HO AGGIUNTO I CAMPI NECESSARI NEGLI STATUS UPDATE, MA NON HO MODIFICATO IL CODICE CHE CREA GLI UPDATE (SIA MANUALI CHE AUTOMATICI).
                // POI SERVE IL CODICE RETROCOMPATIBILE PER I VECCHI TICKET O UNA MIGGRAZIONE CHE MODIFICHI GLI UPDATE ESISTENTI AGGIUNGENDO IL NUOVO CAMPO.
                // foreach ($ticket->statusUpdates as $update) {
                //     if ($update->type == 'status') {

                //         if (strpos($update->content, 'In attesa') !== false) {
                //             $avanzamento['attesa']++;
                //         }
                //         if (
                //             (strpos($update->content, 'Assegnato') !== false) || (strpos($update->content, 'assegnato') !== false)
                //         ) {
                //             $avanzamento['assegnato']++;
                //         }
                //         if (strpos($update->content, 'In corso') !== false) {
                //             $avanzamento['in_corso']++;
                //         }
                //     }
                // }

                //? Chiusura

                $ticket->ticket_type = $ticket->ticketType ?? null;

                // Nasconde i dati per gli admin se l'utente non è admin
                if ($user['is_admin'] != 1) {

                    $ticket->setRelation('status_updates', null);
                    $ticket->makeHidden(['admin_user_id', 'group_id', 'priority', 'actual_processing_time']);
                }

                $ticket['messages'] = $ticket->messages()->with('user')->get();
                $author = $ticket->user()->first();
                if ($author->is_admin == 1) {
                    $ticket['opened_by'] = 'Supporto';
                } else {
                    $ticket['opened_by'] = $author->name.' '.$author->surname;
                }

                $tickets_data[] = [
                    'data' => $ticket,
                    'webform_data' => $webform_data,
                    'status_updates' => $avanzamento,
                    'closing_message' => $this->reportClosingMessage($ticket),

                ];
            }
        }

        if ($request->useCache) {
            $tickets_batch_data = Cache::remember($cacheKey, now()->addMinutes(60), function () use ($tickets_data) {
                return $tickets_data;
            });
        } else {
            $tickets_batch_data = $tickets_data;
        }

        return response([
            'data' => $tickets_batch_data,
        ], 200);
    }

    public function search(Request $request)
    {

        $search = trim((string) $request->query('q', ''));

        $tickets = Ticket::query()
            ->with(['messages', 'company', 'user', 'ticketType.category'])
            ->when($search !== '', function (Builder $query) use ($search) {
                $like = '%'.$search.'%';

                $query->where(function (Builder $subQuery) use ($like) {
                    $subQuery->where('description', 'like', $like)
                        ->orWhere('stage_id', 'like', $like)
                        ->orWhereHas('user', function (Builder $userQuery) use ($like) {
                            $userQuery->where('name', 'like', $like)
                                ->orWhere('surname', 'like', $like);
                        })
                        ->orWhereHas('company', function (Builder $companyQuery) use ($like) {
                            $companyQuery->where('name', 'like', $like);
                        });
                });
            })
            ->get();

        $tickets_messages = TicketMessage::query()
            ->when($search !== '', function (Builder $query) use ($search) {
                $query->where('message', 'like', '%'.$search.'%');
            })
            ->get();

        $ticket_ids_with_messages = $tickets_messages->pluck('ticket_id')->unique();
        $tickets_with_messages = Ticket::whereIn('id', $ticket_ids_with_messages)
            ->with(['messages', 'company', 'user', 'ticketType.category'])
            ->get();
        $tickets = $tickets->merge($tickets_with_messages)->unique('id')->values();

        $tickets = $tickets->map(function ($ticket) {

            $user = $ticket->user;
            $openedBy = $user ? trim($user->name.' '.$user->surname) : null;
            $companyName = optional($ticket->company)->name;
            $ticketType = $ticket->ticketType;

            $messages_map = $ticket->messages->map(function ($message) {
                return [
                    'id' => $message->id,
                    'message' => $message->message,
                ];
            });

            return [
                'id' => $ticket->id,
                'ticket_opened_by' => $openedBy,
                'company' => $companyName,
                'category' => optional($ticketType?->category)->name,
                'ticket_type' => $ticketType?->name,
                'opened_at' => $ticket->created_at,
                'description' => $ticket->description,
                'messages' => $messages_map,
            ];
        });

        return response()->json($tickets);
    }

    //? Nuove funzioni di assegnazione

    /**
     * La funzione di assegnazione riceve come parametri:
     * - ticket_id
     * - group_id
     * - user_id
     * - messaggio
     *
     * Una volta verificati i permessi dell'utente che fa la richiesta, crea un record in TicketAssignmentHistoryRecord con gli attuali dati del ticket.
     * Dopodichè aggiorna il ticket con i nuovi dati.
     * Infine crea un TicketStatusUpdate con il messaggio di assegnazione ed annessa notifica.
     * Se il ticket viene assegnato ad un utente, lo stato del ticket viene aggiornato in "Assegnato" se era "Nuovo".
     */
    public function assign(Request $request)
    {

        $request->validate([
            'ticket_id' => 'required|int|exists:tickets,id',
            'group_id' => 'required|int|exists:groups,id',
            'user_id' => 'required|int|exists:users,id',
            'message' => 'required|string',
        ]);

        $authUser = $request->user();
        if ($authUser['is_admin'] != 1) {
            return response([
                'message' => 'The user must be an admin.',
            ], 401);
        }

        $ticket = Ticket::where('id', $request->ticket_id)->first();

        if ($ticket == null) {
            return response([
                'message' => 'Ticket not found',
            ], 404);
        }

        // Crea un record di partenza nella history se non ce ne sono.

        if ($ticket->assignmentHistoryRecords()->count() == 0) {
            $historyRecord = TicketAssignmentHistoryRecord::create([
                'ticket_id' => $ticket->id,
                'group_id' => $ticket->group_id,
                'admin_user_id' => $ticket->admin_user_id,
                'message' => 'Record di partenza',
            ]);
        }

        $historyRecord = TicketAssignmentHistoryRecord::create([
            'ticket_id' => $ticket->id,
            'group_id' => $request->group_id,
            'admin_user_id' => $request->user_id,
            'message' => $request->message,
        ]);

        $ticket->update([
            'group_id' => $request->group_id ?? $ticket->group_id,
            'admin_user_id' => $request->user_id ?? $ticket->admin_user_id,
            'assigned' => true,
            'last_assignment_id' => $historyRecord->id,
        ]);

        $message = 'Assegnazione ticket all\'utente '.($request->user_id ? User::find($request->user_id)->name.' '.User::find($request->user_id)->surname : 'Nessuno').' del gruppo '.($request->group_id ? Group::find($request->group_id)->name : 'Nessuno').', con la motivazione: '.($request->message ?? 'Nessuna motivazione');

        $update = TicketStatusUpdate::create([
            'ticket_id' => $ticket->id,
            'user_id' => $authUser->id,
            'content' => $message,
            'type' => 'assign',
        ]);

        dispatch(new SendUpdateEmail($update));

        // Invalida la cache per chi ha creato il ticket e per i referenti.
        $ticket->invalidateCache();

        $oldStageId = $ticket->stage_id;
        // Se lo stato è 'Nuovo' aggiornarlo in assegnato
        $closedStageId = TicketStage::where('system_key', 'closed')->value('id');
        $newStageId = TicketStage::where('system_key', 'new')->value('id');
        $assignedStageId = TicketStage::where('system_key', 'assigned')->value('id');
        if ($ticket->stage_id == $newStageId && $request->user_id != null) {
            $ticket->update(['stage_id' => $assignedStageId]);
            $newStageText = TicketStage::find($ticket->stage_id)?->name ?? 'N/A';
            $update = TicketStatusUpdate::create([
                'ticket_id' => $ticket->id,
                'user_id' => $authUser->id,
                'old_stage_id' => $oldStageId,
                'new_stage_id' => $assignedStageId,
                'content' => 'Modifica automatica: Stato del ticket modificato in "'.$newStageText.'"',
                'type' => 'status',
            ]);
            // Invalida la cache per chi ha creato il ticket e per i referenti.
            $ticket->invalidateCache();
        }

        return response([
            'ticket' => $ticket,
            'assignment_history_record' => $historyRecord,
        ], 200);

    }

    /**
     * Recupera la history delle assegnazioni di un ticket.
     */
    public function asignmentHistory(Ticket $ticket)
    {

        $history = $ticket->assignmentHistoryRecords()->with([
            'adminUser',
            'group',
        ])->get();

        return response([
            'history' => $history,
        ], 200);

    }

    /**
     * La funzione di riassegnazione riceve come parametri:
     * - id della history a cui si deve tornare
     * - messaggio
     *
     * Dopo di che si assegna il ticket a utente e gruppo di quel record, si crea un nuovo record in history con i dati attuali del ticket e si crea un TicketStatusUpdate con il messaggio di riassegnazione.
     */
    public function reassign(Request $request)
    {

        $request->validate([
            'history_id' => 'required|int|exists:ticket_assignment_history_records,id',
            'message' => 'required|string',
        ]);

        $authUser = $request->user();

        if ($authUser['is_admin'] != 1) {
            return response([
                'message' => 'The user must be an admin.',
            ], 401);
        }

        $historyRecord = TicketAssignmentHistoryRecord::where('id', $request->history_id)->with([
            'adminUser',
            'group',
        ])->first();

        if ($historyRecord == null) {
            return response([
                'message' => 'History record not found',
            ], 404);
        }

        $ticket = Ticket::where('id', $historyRecord->ticket_id)->first();
        if ($ticket == null) {
            return response([
                'message' => 'Ticket not found',
            ], 404);
        }

        $newHistoryRecord = TicketAssignmentHistoryRecord::create([
            'ticket_id' => $ticket->id,
            'group_id' => $ticket->group_id,
            'admin_user_id' => $historyRecord->admin_user_id,
            'message' => $request->message,
        ]);

        $ticket->update([
            'group_id' => $historyRecord->group_id,
            'admin_user_id' => $historyRecord->admin_user_id,
            'assigned' => true,
            'last_assignment_id' => $newHistoryRecord->id,
        ]);

        $message = 'Riassegnazione ticket all\'utente '.($historyRecord->adminUser ? $historyRecord->adminUser->name.' '.$historyRecord->adminUser->surname : 'Nessuno').' del gruppo '.($historyRecord->group ? $historyRecord->group->name : 'Nessuno').', con la motivazione: '.($request->message ?? 'Nessuna motivazione');
        $update = TicketStatusUpdate::create([
            'ticket_id' => $ticket->id,
            'user_id' => $authUser->id,
            'content' => $message,
            'type' => 'assign',
        ]);

        dispatch(new SendUpdateEmail($update));

        // Invalida la cache per chi ha creato il ticket e per i referenti.
        $ticket->invalidateCache();

        return response([
            'ticket' => $ticket,
            'assignment_history_record' => $newHistoryRecord,
        ], 200);

    }

    public function getCurrentHandler(Ticket $ticket)
    {

        $admin_handler = null;
        if ($ticket->admin_user_id !== null) {
            $adminUser = User::select('id', 'name', 'surname')->find($ticket->admin_user_id);
            if ($adminUser) {
                $admin_handler = [
                    'id' => $adminUser->id,
                    'name' => trim($adminUser->name.' '.($adminUser->surname ?? '')),
                ];
            }
        }

        $group_handler = null;
        if ($ticket->group_id !== null) {
            $groupModel = Group::select('id', 'name')->find($ticket->group_id);
            if ($groupModel) {
                $group_handler = [
                    'id' => $groupModel->id,
                    'name' => $groupModel->name,
                ];
            }
        }

        return response([
            'handler' => [
                'admin' => $admin_handler,
                'group' => $group_handler,
            ],
        ], 200);
    }

    /**
     * Helper method per trovare un ticket con le relazioni necessarie
     */
    private function findTicketWithRelations($id)
    {
        return Ticket::where('id', $id)->with([
            'ticketType' => function ($query) {
                $query->with('category');
            },
            'hardware' => function ($query) {
                $query->with('hardwareType');
            },
            'company' => function ($query) {
                $query->select('id', 'name', 'logo_url');
            },
            'user' => function ($query) {
                $query->select('id', 'name', 'surname', 'email', 'is_admin');
            },
            'files',
        ])->first();
    }

    /**
     * Verifica se l'utente può visualizzare il ticket
     */
    private function canViewTicket($user, $ticket): bool
    {
        if ($user->is_superadmin) {
            return true;
        }

        // Admin con accesso al gruppo del ticket
        if ($user->is_admin && $this->userBelongsToTicketGroup($user, $ticket)) {
            return true;
        }

        $selectedCompany = $user->selectedCompany();

        // Controlli per utenti senza company selezionata
        if (! $selectedCompany) {
            return $this->hasAssignmentHistory($user, $ticket) ||
                   $this->isReferer($user, $ticket) ||
                   $this->isDataOwner($user, $ticket);
        }

        // Controlli per utenti con company selezionata
        return ($this->isSameCompany($selectedCompany, $ticket) &&
                ($user->is_company_admin || $ticket->user_id === $user->id)) ||
               $this->hasAssignmentHistory($user, $ticket) ||
               $this->isReferer($user, $ticket) ||
               $this->isDataOwner($user, $ticket);
    }

    private function canAccessMainTicket($user, $ticket): bool
    {
        return $ticket->isViewableAsMainTicketBy($user);
    }

    private function userBelongsToAnyTicketCompany($user, $ticket): bool
    {
        return $user->companies()->where('companies.id', $ticket->company_id)->exists();
    }

    /**
     * Verifica se l'utente appartiene al gruppo del ticket
     */
    private function userBelongsToTicketGroup($user, $ticket): bool
    {
        return $user->groups->contains('id', $ticket->group_id);
    }

    /**
     * Verifica se l'utente ha uno storico di assegnazione per questo ticket
     */
    private function hasAssignmentHistory($user, $ticket): bool
    {
        return \App\Models\TicketAssignmentHistoryRecord::where('ticket_id', $ticket->id)
            ->where('admin_user_id', $user->id)
            ->exists();
    }

    /**
     * Verifica se l'utente è il referer del ticket
     */
    private function isReferer($user, $ticket): bool
    {
        return $ticket->referer && $ticket->referer->id === $user->id;
    }

    /**
     * Verifica se l'utente è il data owner dell'azienda del ticket
     */
    private function isDataOwner($user, $ticket): bool
    {
        return $ticket->company && $ticket->company->data_owner_email === $user->email;
    }

    /**
     * Verifica se il ticket appartiene alla stessa azienda dell'utente
     */
    private function isSameCompany($selectedCompany, $ticket): bool
    {
        return $ticket->company_id === $selectedCompany->id;
    }

    /**
     * Nasconde i dati del supporto se necessario
     */
    private function maskSupportUserIfNeeded($user, $ticket): void
    {
        if (! $user->is_admin && $ticket->user->is_admin) {
            $ticket->user->makeHidden(['id', 'name', 'surname', 'email']);
        }
    }

    private function supportUserDisplayName(User $supportUser, User $viewer): string
    {
        if (! $viewer->is_admin) {
            return 'Supporto';
        }

        if ($viewer->support_author_display === 'full_name') {
            return trim($supportUser->name.' '.($supportUser->surname ?? '')) ?: 'Supporto';
        }

        return 'Supporto - '.$supportUser->id;
    }

    /**
     * Segna i messaggi come letti
     */
    private function markMessagesAsRead($user, $ticket): void
    {
        if ($user->is_admin) {
            if (isset($ticket->admin_user_id) &&
                $ticket->admin_user_id === $user->id &&
                $ticket->unread_mess_for_adm > 0) {
                $ticket->update(['unread_mess_for_adm' => 0]);
                $this->clearUserCache($user);
            }
        } elseif ($ticket->unread_mess_for_usr > 0) {
            $ticket->update(['unread_mess_for_usr' => 0]);
            $this->clearUserCache($user);
        }
    }

    /**
     * Aggiunge campi virtuali per il frontend
     */
    private function addVirtualFields(Ticket $ticket, User $user): void
    {
        $links = $this->visibleParentLinks($ticket, $user);
        $ticket->linked_children = $links['children'];
        $ticket->child_ticket_id = $links['children']->firstWhere('type', Ticket::PARENT_REPLACEMENT)['id'] ?? null;
        $ticket->parent_ticket_id = $links['parent']['id'] ?? null;
        $ticket->parent_link_type = $links['parent']['type'] ?? null;

        $reopenChild = $ticket->reopenedChild()->first();
        $ticket->reopen_child_ticket_id = $reopenChild && $this->canViewTicket($user, $reopenChild) ? $reopenChild->id : null;
        $closingUpdate = $ticket->statusUpdates()->where('type', 'closing')->latest('created_at')->first();
        $ticket->closed_at = $closingUpdate?->created_at;
        $closedStageId = TicketStage::where('system_key', 'closed')->value('id');
        $ticket->can_reopen = $this->canReopenTicket($ticket, $closedStageId, $closingUpdate);
        $ticket->can_notify_data_owner = $user->is_admin
            && filter_var($ticket->company?->data_owner_email, FILTER_VALIDATE_EMAIL) !== false;
        $ticket->can_manage_linked_tickets = $user->is_admin && $this->canViewTicket($user, $ticket);
    }

    private function visibleParentLinks(Ticket $ticket, User $user): array
    {
        $children = $ticket->children()->orderBy('id')->get()
            ->filter(fn (Ticket $child) => $this->canViewTicket($user, $child))
            ->map(fn (Ticket $child) => [
                'id' => $child->id,
                'type' => $child->parent_link_type ?? Ticket::PARENT_REPLACEMENT,
            ])->values();

        $parent = $ticket->parent;
        $ticket->unsetRelation('parent');

        return [
            'parent' => $parent && $this->canViewTicket($user, $parent) ? [
                'id' => $parent->id,
                'type' => $ticket->parent_link_type ?? Ticket::PARENT_REPLACEMENT,
            ] : null,
            'children' => $children,
        ];
    }

    private function reportClosingMessage(Ticket $ticket): array
    {
        $update = $ticket->statusUpdates()->where('type', 'closing')->latest('created_at')->latest('id')->first();

        return [
            'message' => $update?->content ?? '',
            'date' => $update?->created_at,
        ];
    }

    private function canReopenTicket(Ticket $ticket, int $closedStageId, ?TicketStatusUpdate $closingUpdate = null, bool $lock = false): bool
    {
        if ($ticket->stage_id != $closedStageId) {
            return false;
        }

        $closingUpdate ??= $ticket->statusUpdates()->where('type', 'closing')->latest('created_at')
            ->when($lock, fn ($query) => $query->lockForUpdate())->first();
        if (! $closingUpdate || $closingUpdate->created_at->lte(now()->subDays(7))) {
            return false;
        }

        return ! $ticket->replacementTickets()->when($lock, fn ($query) => $query->lockForUpdate())->first(['id'])
            && ! $ticket->reopenedChild()->when($lock, fn ($query) => $query->lockForUpdate())->first(['id']);
    }

    /**
     * Pulisce la cache dell'utente
     */
    private function clearUserCache($user): void
    {
        cache()->forget('user_'.$user->id.'_tickets');
        cache()->forget('user_'.$user->id.'_tickets_with_closed');
    }

    /**
     * Gestisce operazioni null-safe per selectedCompany
     */
    private function getSelectedCompanyId($user)
    {
        $selectedCompany = $user->selectedCompany();

        return $selectedCompany ? $selectedCompany->id : null;
    }
}
