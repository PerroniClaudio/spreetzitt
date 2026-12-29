<?php

namespace App\Http\Controllers;

use App\Models\Company;
use App\Models\Ticket;
use App\Models\TicketType;
use App\Models\TicketTypeCategory;
use App\Models\TypeFormFields;
use App\Support\TicketWebformDefinition;
use App\Support\TicketWebformLimits;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class TicketTypeController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index(Request $request)
    {

        // Si può decidere di non filtrarli prima, nel caso si dovessero vedere in qualche caso nel frontend.
        $ticketTypes = TicketType::where('is_deleted', false)->with('category')->get();
        if ($request->user()->is_superadmin == false) {
            $ticketTypes->makeHidden(['hourly_cost', 'hourly_cost_expires_at']);
        }
        // $ticketTypes = TicketType::with('category')->get();

        return response([
            'ticketTypes' => $ticketTypes,
        ], 200);
    }

    public function categories()
    {

        // $ticketTypeCategories = TicketTypeCategory::where("is_deleted", false)->get();
        $ticketTypeCategories = TicketTypeCategory::where('is_deleted', false)
            ->orderBy('name')
            ->orderBy('is_problem', 'desc')
            ->get();

        return response([
            'categories' => $ticketTypeCategories,
        ], 200);
    }

    public function updateCategory(Request $request, TicketTypeCategory $ticketTypeCategory)
    {

        $validated = $request->validate([
            'name' => 'required',
            'is_problem' => 'required',
            'is_request' => 'required',
        ]);

        $ticketTypeCategory->update($validated);

        return response([
            'ticketTypeCategory' => $ticketTypeCategory,
        ], 200);
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create()
    {
        //
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {

        $validated = $request->validate([
            'name' => 'required',
            'ticket_type_category_id' => 'required',
            // 'company_id' => 'required|numeric',
            'default_priority' => 'required|string',
            'default_sla_solve' => 'required|numeric',
            'default_sla_take' => 'required|numeric',
            'is_master' => 'required|boolean',
            'is_scheduling' => 'required|boolean',
            'is_project' => 'required|boolean',
        ]);

        // $ticketType = TicketType::create($validated);

        $fillableFields = array_merge(
            $request->only((new TicketType)->getFillable())
        );
        $ticketType = TicketType::create($fillableFields);

        return response([
            'ticketType' => $ticketType,
        ], 200);
    }

    public function storeCategory(Request $request)
    {

        $validated = $request->validate([
            'name' => 'required',
            'is_problem' => 'required',
            'is_request' => 'required',
        ]);

        $ticketTypeCategory = TicketTypeCategory::create($validated);

        return response([
            'ticketTypeCategory' => $ticketTypeCategory,
        ], 200);
    }

    /**
     * Display the specified resource.
     */
    public function show(TicketType $ticketType)
    {

        $ticketType = TicketType::where('id', $ticketType->id)->with('category')->first();

        return response([
            'ticketType' => $ticketType,
        ], 200);
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(TicketType $ticketType)
    {
        //
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, TicketType $ticketType)
    {

        $validated = $request->validate([
            'name' => 'required|string',
            'ticket_type_category_id' => 'required|numeric',
            'default_priority' => 'required|string',
            'default_sla_take' => 'required|numeric',
            'default_sla_solve' => 'required|numeric',
        ]);

        // $request['company_id'] = $request['company_id'] ? $request['company_id'] : null;
        // controllo ticket della compagnia precedente. se non ce ne sono si può modificare la compagnia, altrimenti no.
        if ($ticketType['company_id'] && $ticketType['company_id'] != $request['company_id']) {
            if ($ticketType->countRelatedTickets() > 0) {
                return response([
                    'message' => 'Nessuna modifica effettuata. Non è possibile modificare '.strtolower(\App\Models\TenantTerm::getCurrentTenantTerm('azienda', 'l\'azienda')).' perché ci sono ticket associati con l\'attuale '.strtolower(\App\Models\TenantTerm::getCurrentTenantTerm('azienda', 'azienda')),
                ], 400);
            }

            // Se è un'operazione strutturata si può cambiare solo se non ha tipi collegati.
            if ($ticketType->slaveTypes()->count() > 0) {
                return response([
                    'message' => 'Nessuna modifica effettuata. Non è possibile modificare '.strtolower(\App\Models\TenantTerm::getCurrentTenantTerm('azienda', 'l\'azienda')).' perché quest\'operazione strutturata ha uno o più tipi collegati nell\'azienda attuale.',
                ], 400);
            }
            // Se è collegato a uno o più tipi "operazione strutturata", non si può cambiare azienda.
            if ($ticketType->masterTypes()->count() > 0) {
                return response([
                    'message' => 'Nessuna modifica effettuata. Non è possibile modificare '.strtolower(\App\Models\TenantTerm::getCurrentTenantTerm('azienda', 'l\'azienda')).' perché questo tipo di ticket è collegato a uno o più operazioni strutturate nell\'azienda attuale.',
                ], 400);
            }
        }
        // if ($ticketType->company_id != $request['company_id'] && $ticketType->countRelatedTickets()) {
        //     return response([
        //         'message' => 'Non è possibile modificare il tipo di ticket perché ci sono ticket associati con l\'attuale azienda',
        //     ], 400);
        // }

        if ($request->user()->is_superadmin) {
            $fillableFields = array_merge(
                $request->only((new TicketType)->getFillable())
            );
        } else {
            $fillableFields = array_merge(
                $request->only(array_diff((new TicketType)->getFillable(), ['hourly_cost', 'hourly_cost_expires_at']))
            );
        }

        // Se si vuole togliere it_referer_limited su un tipo master, verifica gli slave obbligatori.
        // Se c'è uno slave obbligatorio limitato ai referenti IT, non si può togliere la limitazione, perchè sarebbe impossibile completare l'apertura a un utente normale.
        if (
            isset($fillableFields['it_referer_limited']) && $fillableFields['it_referer_limited'] == 0 &&
            $ticketType->is_master == 1
        ) {
            $requiredSlaves = $ticketType->slaveTypes()->wherePivot('is_required', 1)->get();
            $hasLimitedSlave = $requiredSlaves->contains(function ($slave) {
                return $slave->it_referer_limited == 1;
            });
            if ($hasLimitedSlave) {
                // Per sicurezza, nel caso non fosse già a 1 lo si corregge.
                if ($ticketType->it_referer_limited != 1) {
                    $ticketType->it_referer_limited = 1;
                    $ticketType->save();
                }

                return response([
                    'message' => 'Non puoi disattivare la limitazione ai referenti IT: uno dei tipi slave obbligatori è limitato ai referenti IT.',
                ], 400);
            }
        }

        $ticketType->update($fillableFields);

        $tt = TicketType::where('id', $ticketType->id)->with('category')->first();

        return response([
            'ticketType' => $tt,
        ], 200);
    }

    /**
     * Update hourly cost and expiration date for a ticket type.
     */
    public function updateHourlyCost(Request $request, TicketType $ticketType)
    {
        $user = $request->user();

        if (! $user->is_superadmin) {
            return response(['message' => 'Unauthorized'], 401);
        }

        $validated = $request->validate([
            'hourly_cost' => 'nullable|numeric|min:0|max:999999.99',
            'hourly_cost_expires_at' => 'nullable|date|after:today',
        ]);

        $ticketType->update($validated);

        $updatedTicketType = TicketType::where('id', $ticketType->id)->with('category')->first();

        return response([
            'ticketType' => $updatedTicketType,
            'message' => 'Costo orario aggiornato con successo',
        ], 200);
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(TicketType $ticketType, Request $request)
    {
        $user = $request->user();
        if (! $user['is_admin']) {
            return response(['message' => 'Unauthorized'], 401);
        }

        $ticketType = TicketType::where('id', $ticketType['id'])->first();

        if ($ticketType->masterTypes()->count() > 0) {
            return response([
                'message' => 'Non è possibile eliminare questo tipo di ticket perché è collegato a uno o più operazioni strutturate. Rimuovere prima quelle associazioni.',
            ], 400);
        }

        // Modificato quando l'azienda è stata resa facoltativa. se non ha l'azienda non dovrebbe avere nemmeno ticket allegati.
        // quindi si elimina direttamente, altrimenti countRelatedTickets dà errore, perchè passa dall'azienda.
        if ($ticketType->company && $ticketType->countRelatedTickets() > 0) {
            $ticketType->update([
                'is_deleted' => true,
            ]);

            return response([
                'message' => 'Ticket type deleted successfully',
            ], 200);
        } else {
            $deleted = TicketType::destroy($ticketType['id']);
            if ($deleted) {
                return response(['message' => 'Ticket type deleted successfully'], 200);
            } else {
                return response(['message' => 'Ticket type not found'], 404);
            }
        }

        return response([
            'message' => 'Ticket type deleted successfully',
        ], 200);
    }

    public function getWebForm($id)
    {

        if ($id == 0) {
            return response([
                'webform' => [],
            ], 200);
        }

        $ticketType = TicketType::findOrFail($id);
        $fields = TicketWebformDefinition::fields($ticketType);
        $slaves = $ticketType->slaveTypes()->with(['category', 'typeFormField.hardwareTypes:id'])->get();
        foreach ($slaves as $slave) {
            $slave->webform_revision = TicketWebformDefinition::revision($slave->typeFormField);
        }

        return response([
            'webform' => $fields,
            'webform_revision' => TicketWebformDefinition::revision($fields),
            'slaves_with_webforms' => $slaves,
        ], 200);
    }

    public function getGroups(TicketType $ticketType)
    {
        $groups = $ticketType->groups()->get();

        return response([
            'groups' => $groups,
        ], 200);
    }

    // public function getCompanies(TicketType $ticketType) {
    //     $companies = $ticketType->companies()->get();

    //     return response([
    //         'companies' => $companies,
    //     ], 200);
    // }

    public function getCompany(TicketType $ticketType)
    {
        $company = $ticketType->company()->get();

        return response([
            'company' => $company,
        ], 200);
    }

    public function updateCompanies(Request $request)
    {

        $validated = $request->validate([
            'ticket_type_id' => 'required',
            'companies' => 'required',
        ]);

        $ticketType = TicketType::where('id', $validated['ticket_type_id'])->first();

        $ticketType->companies()->sync($validated['companies']);

        return response([
            'ticketType' => $ticketType,
        ], 200);
    }

    // public function deleteCompany(Request $request) {

    //     $validated = $request->validate([
    //         'ticket_type_id' => 'required',
    //         'company_id' => 'required',
    //     ]);

    //     $ticketType = TicketType::where('id', $validated['ticket_type_id'])->first();

    //     $ticketType->companies()->detach($validated['company_id']);

    //     $companies = $ticketType->companies()->get();

    //     return response([
    //         'companies' => $companies,
    //     ], 200);
    // }

    // public function updateSla(Request $request) {

    //     $validated = $request->validate([
    //         'ticket_type_id' => 'required',
    //         'company_id' => 'required',
    //         'sla_taking_charge' => 'required',
    //         'sla_resolving' => 'required',
    //     ]);

    //     $ticketType = TicketType::where('id', $validated['ticket_type_id'])->first();

    //     $ticketType->companies()->updateExistingPivot(
    //         $validated['company_id'],
    //         [
    //             'sla_taking_charge' => $validated['sla_taking_charge'],
    //             'sla_resolving' => $validated['sla_resolving'],
    //         ]
    //     );

    //     $companies = $ticketType->companies()->get();

    //     return response([
    //         'companies' => $companies,
    //     ], 200);
    // }

    public function updateGroups(Request $request)
    {

        $validated = $request->validate([
            'ticket_type_id' => 'required',
            'groups' => 'required',
        ]);

        $ticketType = TicketType::where('id', $validated['ticket_type_id'])->first();

        $ticketType->groups()->sync($validated['groups']);

        return response([
            'ticketType' => $ticketType,
        ], 200);
    }

    public function deleteGroups(Request $request)
    {

        $validated = $request->validate([
            'ticket_type_id' => 'required',
            'group_id' => 'required',
        ]);

        $ticketType = TicketType::where('id', $validated['ticket_type_id'])->first();

        $ticketType->groups()->detach($validated['group_id']);

        $groups = $ticketType->groups()->get();

        return response([
            'groups' => $groups,
        ], 200);
    }

    public function createFormField(Request $request)
    {
        abort_unless($request->user()->is_admin, 403);
        $data = $request->validate(['ticket_type_id' => 'required|integer|exists:ticket_types,id']);
        $request->mergeIfMissing(['field_name' => 'campo_'.Str::uuid()]);

        return DB::transaction(function () use ($request, $data) {
            $ticketType = TicketType::lockForUpdate()->findOrFail($data['ticket_type_id']);
            $field = $ticketType->typeFormField()->make([
                'order' => ($ticketType->typeFormField()->reorder()->max('order') ?? -1) + 1,
            ]);

            return response(['formField' => $this->saveFormField($request, $field)], 200);
        });
    }

    public function updateFormField(Request $request, TypeFormFields $formField)
    {
        abort_unless($request->user()->is_admin, 403);

        return DB::transaction(function () use ($request, $formField) {
            $ticketType = TicketType::lockForUpdate()->findOrFail($formField->ticket_type_id);
            $field = $ticketType->typeFormField()->findOrFail($formField->id);
            $request->mergeIfMissing($field->only([
                'field_name', 'field_label', 'field_type', 'required', 'options',
                'hardware_limit', 'include_no_type_hardware', 'hardware_accessory_include',
                'property_limit', 'include_no_type_property',
            ]) + [
                'hardware_types' => $field->hardwareTypes()->pluck('hardware_types.id')->all(),
                'property_types' => $field->property_types,
            ]);
            if ($request->field_type === $field->field_type) {
                $request->mergeIfMissing(['limits' => $field->limits]);
            }

            return response(['formField' => $this->saveFormField($request, $field)], 200);
        });
    }

    private function saveFormField(Request $request, TypeFormFields $field): TypeFormFields
    {
        $unique = fn ($column) => Rule::unique('type_form_fields', $column)
            ->where('ticket_type_id', $field->ticket_type_id)->ignore($field->id);
        $accessoryValues = array_keys(config('app.hardware_accessory_include_values', []));
        $nameRules = ['required', 'string', 'max:255'];
        $labelRules = ['required', 'string', 'max:255'];

        if ($request->field_name !== $field->field_name) {
            $nameRules = [...$nameRules, $unique('field_name'), 'not_in:description,form_warning'];
        }
        if ($request->field_label !== $field->field_label || $request->field_type !== $field->field_type) {
            $labelRules = [
                ...$labelRules,
                $unique('field_label'),
                'not_in:description,office,referer,referer_it,Identificativo,__proto__,constructor,prototype',
                'regex:/^[^\[\]]+$/u',
            ];
        }

        $data = $request->validate([
            'field_name' => $nameRules,
            'field_label' => $labelRules,
            'field_type' => 'required|in:text,textarea,date,number,email,tel,url,checkbox,radio,select,hardware,property',
            'required' => 'required|boolean',
            'placeholder' => 'nullable|string|max:255',
            'description' => 'sometimes|nullable|string|max:255',
            'default_value' => 'sometimes|nullable|string|max:255',
            'validation' => 'sometimes|nullable|string|max:255',
            'validation_message' => 'sometimes|nullable|string|max:255',
            'help_text' => 'sometimes|nullable|string|max:255',
            'options' => 'exclude_unless:field_type,radio,select|required|string|max:1000',
            'hardware_limit' => 'exclude_unless:field_type,hardware|required|integer|min:1|max:2147483647',
            'include_no_type_hardware' => 'exclude_unless:field_type,hardware|required|boolean',
            'hardware_accessory_include' => ['exclude_unless:field_type,hardware', 'required', Rule::in($accessoryValues)],
            'hardware_types' => 'exclude_unless:field_type,hardware|nullable|array',
            'hardware_types.*' => 'integer|distinct|exists:hardware_types,id',
            'property_limit' => 'exclude_unless:field_type,property|required|integer|min:1|max:2147483647',
            'include_no_type_property' => 'exclude_unless:field_type,property|required|boolean',
            'property_types' => 'exclude_unless:field_type,property|nullable|array',
            'property_types.*' => 'integer|distinct|between:1,5',
        ]);

        if (isset($data['options']) && ! array_filter(explode(';', $data['options']), fn ($option) => trim($option) !== '')) {
            throw ValidationException::withMessages(['options' => 'Inserisci almeno un’opzione.']);
        }

        $hardwareTypes = $data['hardware_types'] ?? [];
        $propertyTypes = $data['property_types'] ?? null;
        unset($data['hardware_types'], $data['property_types']);

        $field->fill($data + [
            'options' => null,
            'hardware_limit' => null,
            'include_no_type_hardware' => false,
            'hardware_accessory_include' => null,
            'property_limit' => null,
            'include_no_type_property' => null,
        ]);
        $field->limits = TicketWebformLimits::validatedConfiguration($field->field_type, $request->input('limits'));
        if ($field->field_type === 'checkbox') {
            $field->required = false;
        }
        $field->property_types = $propertyTypes;
        $field->save();
        $field->hardwareTypes()->sync($hardwareTypes);

        return $field->load('hardwareTypes:id');
    }

    public function reorderFormFields(Request $request, TicketType $ticketType)
    {
        abort_unless($request->user()->is_admin, 403);
        $data = $request->validate([
            'field_ids' => 'present|array',
            'field_ids.*' => 'required|integer|distinct',
        ]);

        DB::transaction(function () use ($ticketType, $data) {
            $lockedType = TicketType::lockForUpdate()->findOrFail($ticketType->id);
            $existingIds = $lockedType->typeFormField()->pluck('id')->map(fn ($id) => (int) $id)->all();
            $requestedIds = array_map('intval', array_values($data['field_ids']));

            if (count($requestedIds) !== count($existingIds) || array_diff($requestedIds, $existingIds)) {
                throw ValidationException::withMessages(['field_ids' => 'I campi del webform sono cambiati. Ricarica l’elenco e riprova.']);
            }

            foreach ($requestedIds as $order => $id) {
                $lockedType->typeFormField()->whereKey($id)->update(['order' => $order]);
            }
        });

        return response()->noContent();
    }

    public function deleteFormField($formFieldId, Request $request)
    {
        abort_unless($request->user()->is_admin, 403);

        $field = TypeFormFields::findOrFail($formFieldId);
        DB::transaction(function () use ($field) {
            $ticketType = TicketType::lockForUpdate()->findOrFail($field->ticket_type_id);
            $ticketType->typeFormField()->findOrFail($field->id)->delete();
        });

        return response(['message' => 'Form field deleted successfully'], 200);
    }

    public function countTicketsInCompany($ticketTypeId)
    {
        $ticketType = TicketType::where('id', $ticketTypeId)->first();
        $count = 0;
        // Non essendo più obbligatoria la compagnia, si deve controllare prima se è stata assegnata.
        if ($ticketType->company) {
            $count = $ticketType->countRelatedTickets();
        }

        return response([
            'count' => $count,
        ], 200);
    }

    public function countTicketsInType(TicketType $ticketType)
    {
        $tickets = $ticketType->tickets()->get();

        return response([
            'tickets' => $tickets,
        ], 200);
    }

    public function duplicateTicketType(Request $request)
    {

        $fields = $request->validate([
            'new_company_id' => 'required|numeric',
            'ticket_type_id' => 'required|numeric',
        ]);

        $user = $request->user();
        if (! $user['is_admin']) {
            return response(['message' => 'Unauthorized'], 401);
        }

        $ticketType = TicketType::where('id', $fields['ticket_type_id'])->first();
        $newTicketType = $ticketType->replicate();
        $newTicketType->company_id = $fields['new_company_id'];
        $success = $newTicketType->save();

        if (! $success) {
            return response([
                'message' => 'Error while duplicating ticket type',
            ], 500);
        }

        $newTicketType = TicketType::where('id', $newTicketType['id'])->with('category')->first();

        // Deve duplicare anche il webform e i gruppi
        TypeFormFields::where('ticket_type_id', $ticketType->id)->get()->each(function ($formField) use ($newTicketType) {
            $newFormField = $formField->replicate();
            $newFormField->ticket_type_id = $newTicketType->id;
            $newFormField->save();
            // Deve duplicare anche le associazioni coi tipi di hardware degli eventuali campi di tipo hardware
            if ($formField->field_type == 'hardware') {
                $newFormField->hardwareTypes()->sync($formField->hardwareTypes()->get());
            }
            // Deve duplicare anche i tipi di immobile degli eventuali campi di tipo property
            if ($formField->field_type == 'property') {
                $newFormField->property_types = $formField->property_types;
                $newFormField->save();
            }
        });

        $ticketType->groups()->get()->each(function ($group) use ($newTicketType) {
            $newTicketType->groups()->attach($group->id);
        });

        return response([
            'ticketType' => $newTicketType,
        ], 200);
    }

    public function getCustomGroups(TicketType $ticketType)
    {
        $customGroups = $ticketType->customGroups()->get();

        return response([
            'customGroups' => $customGroups,
        ], 200);
    }

    public function getAvailableCustomGroups(TicketType $ticketType)
    {
        $customGroups = $ticketType->customGroups()->get();

        $company = Company::where('id', $ticketType->company_id)->first();

        $allCustomGroups = $company ? $company->customUserGroups()->get() : collect();

        $availableCustomGroups = $allCustomGroups->diff($customGroups);

        return response([
            'customGroups' => $availableCustomGroups,
        ], 200);
    }

    public function addCustomGroup(Request $request)
    {
        $fields = $request->validate([
            'ticket_type_id' => 'required|numeric',
            'custom_user_group_ids' => 'required|json',
        ]);

        $group_ids = json_decode($fields['custom_user_group_ids']);

        $ticketType = TicketType::where('id', $fields['ticket_type_id'])->first();

        $ticketType->customGroups()->syncWithoutDetaching($group_ids);

        $customGroups = $ticketType->customGroups()->get();

        return response([
            'customGroups' => $customGroups,
        ], 200);
    }

    public function removeCustomGroup(Request $request)
    {
        $fields = $request->validate([
            'ticket_type_id' => 'required|numeric',
            'custom_user_group_id' => 'required|numeric',
        ]);

        $ticketType = TicketType::where('id', $fields['ticket_type_id'])->first();
        $ticketType->customGroups()->detach($fields['custom_user_group_id']);

        $customGroups = $ticketType->customGroups()->get();

        return response([
            'customGroups' => $customGroups,
        ], 200);
    }

    public function setCustomGroupExclusive(TicketType $ticketType, Request $request)
    {
        $fields = $request->validate([
            'is_custom_group_exclusive' => 'required|boolean',
        ]);

        $ticketType->update($fields);

        return response([
            'ticketType' => $ticketType,
        ], 200);
    }

    public function context(TicketType $ticketType)
    {

        $ticketType->load('category', 'company');

        $context = [
            'company' => $ticketType->company,
            'category' => $ticketType->category,
            'type_id' => $ticketType->id,
            'isRequest' => $ticketType->category?->is_request,
            'isProblem' => $ticketType->category?->is_problem,
        ];

        return response([
            'context' => $context,
        ], 200);
    }

    public function getSlaveTypes(TicketType $ticketType)
    {
        $slaveTypes = $ticketType->slaveTypes()->with('category')->get();

        return response([
            'slaveTypes' => $slaveTypes,
        ], 200);
    }

    public function editSlaveTypes(TicketType $ticketType, Request $request)
    {
        /**
         * Expected structure:
         * slave_types = '[{"id": 1, "is_required": true}, {"id": 2, "is_required": false}]'
         */
        DB::beginTransaction();
        try {

            $fields = $request->validate([
                'slave_types' => 'required|json',
            ]);

            $slave_types = json_decode($fields['slave_types'], true);

            $pivotData = [];
            foreach ($slave_types as $slave) {
                $tempTicketType = TicketType::find($slave['id']);
                if (! $tempTicketType) {
                    throw new \Exception('Uno dei tipi di ticket selezionati non esiste.');
                }
                if ($tempTicketType->is_master || $tempTicketType->is_scheduling) {
                    throw new \Exception('Nessun collegamento effettuato, perchè uno dei tipi di ticket selezionati non si può collegare. (es. è un tipo operazione strutturata o attività programmata/master)');
                }
                if ($tempTicketType->company_id != $ticketType->company_id) {
                    throw new \Exception('Nessun collegamento effettuato, perchè uno dei tipi di ticket selezionati non appartiene alla stessa '.strtolower(\App\Models\TenantTerm::getCurrentTenantTerm('azienda', 'azienda')).'.');
                }
                $pivotData[$slave['id']] = ['is_required' => $slave['is_required']];
            }
            $ticketType->slaveTypes()->sync($pivotData);

            // Se uno degli slave associati ha is_required=1 nella pivot e it_referer_limited=1, aggiorna il master
            $updatedSlaves = $ticketType->slaveTypes()->get();
            $refererLimited = false;
            $warning = null;
            foreach ($updatedSlaves as $slave) {
                $pivot = $slave->pivot;
                if ($pivot && $pivot->is_required == 1 && $slave->it_referer_limited == 1) {
                    $refererLimited = true;
                    break;
                }
            }
            if ($refererLimited && ($ticketType->it_referer_limited != 1)) {
                $ticketType->it_referer_limited = 1;
                $ticketType->save();
                $warning = 'Attenzione: Il tipo principale è stato impostato come "Limitato ai referenti IT", perchè uno dei tipi associati è sia obbligatorio che limitato ai referenti IT.';
            }

            $slaveTypes = $ticketType->slaveTypes()->get();

            DB::commit();

            return response([
                'slaveTypes' => $slaveTypes,
                'warning' => $warning,
            ], 200);
        } catch (\Exception $e) {
            DB::rollBack();

            return response([
                'message' => $e->getMessage(),
            ], 400);
        }
    }

    // Prende tutti i possibili tipi di ticket slave
    // che si possono associare a questo master type (compresi quelli già associati)
    public function getAvailableSlaveTypes(TicketType $ticketType)
    {
        if (! $ticketType->is_master || ! $ticketType->company()) {
            return response([
                'availableTypes' => [],
            ], 200);
        }
        $allTypes = TicketType::where([
            ['is_deleted', false],
            ['company_id', $ticketType->company_id],
            ['id', '!=', $ticketType->id],
            ['is_master', false],
            ['is_scheduling', false],
        ])
            ->with('category')
            ->get();

        // $availableSlaveTypes = $ticketType->slaveTypes()->get();
        // $availableTypes = $allTypes->diff($availableSlaveTypes);

        return response([
            'availableSlaveTypes' => $allTypes,
        ], 200);
    }
}
