<?php
namespace App\Http\Controllers;
use App\Models\AuditLog;
use Illuminate\Http\Request;

class AuditLogController extends Controller{
    public function index(Request $request){
        $user = $request->user();
        $query = AuditLog::query();

        //Separar por organización (el super_admin ve todo)
        if($user->role !== 'super_admin'){
            $query->where('organization_id', $user->organization_id);
        }

        //filtros
        if($request->filled('entity_type')){
            $query->where('entity_type', $request->entity_type);
        }

        if($request->filled('action')){
            $query->where('action', $request->action);
        }

        if($request->filled('user_id')){
            $query->where('user_id', $request->user_id);
        }

        if($request->filled('start_date')){
            $query->where('created_at', '>=', $request->start_date . 'T00:00:00.000Z');
        }

        if($request->filled('end_date')){
            $query->where('created_at', '<=', $request->end_date . 'T23:59:59.999Z');
        }

        $logs = $query->orderBy('created_at', 'desc')->paginate(15);

        return response()->json($logs);
    }
}