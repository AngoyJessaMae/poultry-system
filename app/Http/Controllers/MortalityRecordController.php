<?php

namespace App\Http\Controllers;

use App\Helpers\ActivityLogger;
use App\Http\Requests\StoreMortalityRecordRequest;
use App\Models\MortalityRecord;
use App\Models\ManagementRequest;
use App\Models\User;
use App\Notifications\ManagementRequestSubmitted;
use App\Services\MortalityRecordService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

use App\Models\Batch;

class MortalityRecordController extends Controller
{
    public function index()
    {
        $this->authorize('viewAny', MortalityRecord::class);
        $query = MortalityRecord::with('batch', 'station', 'user');
        if (auth()->user()->isWorker()) {
            $query->where('user_id', auth()->id());
        }
        $mortalityRecords = $query->get();
        $view = auth()->user()->isManager() ? 'manager.mortality-records.index' : 'worker.mortality-records.index';
        return view($view, compact('mortalityRecords'));
    }

    public function create()
    {
        $this->authorize('create', MortalityRecord::class);
        $batches = Batch::where('status', 'active')->get();
        $view = auth()->user()->isManager() ? 'manager.mortality-records.create' : 'worker.mortality-records.create';
        return view($view, compact('batches'));
    }

    public function store(StoreMortalityRecordRequest $request)
    {
        $this->authorize('create', MortalityRecord::class);

        $data = $request->validated();

        if (auth()->user()->isWorker()) {
            $batch = Batch::findOrFail($data['batch_id']);
            if ($batch->status !== 'active' || $batch->current_quantity < $data['count']) {
                return back()->withErrors(['count' => 'Mortality count cannot be greater than the current active batch quantity.'])->withInput();
            }

            $data['batch_code'] = $batch->batch_code;
            $managementRequest = ManagementRequest::create([
                'request_type' => 'mortality',
                'request_key' => Str::uuid()->toString(),
                'requested_by' => auth()->id(),
                'status' => 'pending',
                'payload' => $data,
            ]);
            User::where('role', 'manager')->get()->each(fn (User $manager) => $manager->notify(new ManagementRequestSubmitted($managementRequest)));
            ActivityLogger::logActivity(auth()->user(), 'submit-management-request', "Submitted mortality request #{$managementRequest->id} for batch {$batch->batch_code}");

            return redirect()->route('worker.management-requests.index')->with('success', 'Mortality record submitted for manager approval.');
        }

        try {
            $mortalityRecord = app(MortalityRecordService::class)->createApprovedRecord($data, auth()->id());
            ActivityLogger::logActivity(auth()->user(), 'create-mortality-record', "Created mortality record #{$mortalityRecord->id} for batch {$mortalityRecord->batch->name} with {$data['count']} chickens affected");
        } catch (\RuntimeException $exception) {
            return back()->withErrors(['count' => $exception->getMessage()])->withInput();
        }

        $route = auth()->user()->isManager() ? 'manager.mortality-records.index' : 'worker.mortality-records.index';
        return redirect()->route($route);
    }

    public function show(MortalityRecord $mortalityRecord)
    {
        $this->authorize('view', $mortalityRecord);
        $view = auth()->user()->isManager() ? 'manager.mortality-records.show' : 'worker.mortality-records.show';
        return view($view, compact('mortalityRecord'));
    }

    public function edit(MortalityRecord $mortalityRecord)
    {
        $this->authorize('update', $mortalityRecord);
        $view = auth()->user()->isManager() ? 'manager.mortality-records.edit' : 'worker.mortality-records.edit';
        return view($view, compact('mortalityRecord'));
    }

    public function update(StoreMortalityRecordRequest $request, MortalityRecord $mortalityRecord)
    {
        $this->authorize('update', $mortalityRecord);
        $data = $request->validated();
        $batch = Batch::findOrFail($data['batch_id']);
        $availableQuantity = $batch->current_quantity;

        if ((int) $mortalityRecord->batch_id === (int) $batch->id) {
            $availableQuantity += $mortalityRecord->count;
        }

        if ($availableQuantity < $data['count']) {
            return back()->withErrors(['count' => 'Mortality count cannot be greater than the current batch quantity.'])->withInput();
        }

        \Illuminate\Support\Facades\DB::transaction(function () use ($mortalityRecord, $data, $batch) {
            $mortalityRecord->update($data);
            
            // Log the activity
            ActivityLogger::logActivity(auth()->user(), 'update-mortality-record', "Updated mortality record #{$mortalityRecord->id} for batch {$batch->name} - new count {$data['count']}");
        });
        $route = auth()->user()->isManager() ? 'manager.mortality-records.index' : 'worker.mortality-records.index';
        return redirect()->route($route);
    }

    public function destroy(MortalityRecord $mortalityRecord)
    {
        $this->authorize('delete', $mortalityRecord);
        // Preserve metadata before deletion
        $mortalityRecord->load('batch');
        $batchName = $mortalityRecord->batch->name;
        $mortalityRecordId = $mortalityRecord->id;
        
        $mortalityRecord->delete();
        
        // Log the activity
        ActivityLogger::logActivity(auth()->user(), 'delete-mortality-record', "Deleted mortality record #{$mortalityRecordId} from batch {$batchName}");
        
        $route = auth()->user()->isManager() ? 'manager.mortality-records.index' : 'worker.mortality-records.index';
        return redirect()->route($route);
    }
}
