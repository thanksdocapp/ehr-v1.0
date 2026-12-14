@extends('admin.layouts.app')

@section('title', 'Create doctor settlement')

@section('breadcrumb')
    <li class="breadcrumb-item"><a href="{{ route('admin.dashboard') }}">Dashboard</a></li>
    <li class="breadcrumb-item"><a href="{{ route('admin.doctor-settlements.index') }}">Doctor settlement requests</a></li>
    <li class="breadcrumb-item active">Create</li>
@endsection

@section('content')
<div class="container-fluid">
    <div class="row justify-content-center">
        <div class="col-lg-7">
            <div class="card shadow">
                <div class="card-body">
                    <h1 class="h4 mb-3">Create settlement for doctor</h1>
                    <p class="text-muted small">
                        Choose the doctor and the <strong>inclusive</strong> payment date range. Line items are built from
                        <strong>completed payments</strong> attributed to that doctor (same rules as booking payments).
                    </p>

                    <form method="post" action="{{ route('admin.doctor-settlements.store') }}">
                        @csrf
                        <div class="mb-3">
                            <label class="form-label" for="doctor_id">Doctor</label>
                            <select name="doctor_id" id="doctor_id" class="form-select @error('doctor_id') is-invalid @enderror" required>
                                <option value="">Select doctor…</option>
                                @foreach($doctors as $doctor)
                                    <option value="{{ $doctor->id }}" {{ (string) old('doctor_id', request('doctor_id')) === (string) $doctor->id ? 'selected' : '' }}>
                                        {{ $doctor->user?->name ?? trim(($doctor->first_name ?? '').' '.($doctor->last_name ?? '')) ?: 'Doctor #'.$doctor->id }}
                                    </option>
                                @endforeach
                            </select>
                            @error('doctor_id')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        </div>
                        <div class="row g-3 mb-3">
                            <div class="col-md-6">
                                <label class="form-label" for="period_start">Period start</label>
                                <input type="date" name="period_start" id="period_start" class="form-control @error('period_start') is-invalid @enderror"
                                       value="{{ old('period_start') }}" required>
                                @error('period_start')<div class="invalid-feedback">{{ $message }}</div>@enderror
                            </div>
                            <div class="col-md-6">
                                <label class="form-label" for="period_end">Period end</label>
                                <input type="date" name="period_end" id="period_end" class="form-control @error('period_end') is-invalid @enderror"
                                       value="{{ old('period_end') }}" required>
                                @error('period_end')<div class="invalid-feedback">{{ $message }}</div>@enderror
                            </div>
                        </div>
                        <div class="mb-3">
                            <label class="form-label">Initial status</label>
                            <select name="initial_status" class="form-select @error('initial_status') is-invalid @enderror" required>
                                <option value="draft" {{ old('initial_status', 'draft') === 'draft' ? 'selected' : '' }}>Draft (review lines before approving)</option>
                                <option value="submitted" {{ old('initial_status') === 'submitted' ? 'selected' : '' }}>Submitted (ready for approve / pay)</option>
                            </select>
                            @error('initial_status')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        </div>
                        <div class="mb-3">
                            <label class="form-label" for="notes">Notes (optional)</label>
                            <textarea name="notes" id="notes" class="form-control @error('notes') is-invalid @enderror" rows="3"
                                      placeholder="Internal note for this settlement">{{ old('notes') }}</textarea>
                            @error('notes')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        </div>
                        <div class="d-flex flex-wrap gap-2">
                            <button type="submit" class="btn btn-primary">Create settlement</button>
                            <a href="{{ route('admin.doctor-settlements.index') }}" class="btn btn-outline-secondary">Cancel</a>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>
</div>
@endsection