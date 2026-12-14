@extends('layouts.pms')
@section('main-content')
@include('partials.pms-styles')
<div class="col-lg-6 col-xl-12">
	<div class="card">
		<div class="card-header pv-card-hader">
			<strong class="pptitle">Counters &mdash; {{ $vessel->name }}</strong>
			@if($canEdit && $counters->isNotEmpty())
			<div class="right-buttons">
				<button type="button" class="btn btn-sm btn-primary pc-save"><i class="fas fa-save"></i> Save all</button>
			</div>
			@endif
		</div>
		<div class="card-body">
			@php
				$ownMeter = $counters->where('dependent', false);
				$sharedCount = $counters->count() - $ownMeter->count();
				$today = now()->toDateString();
			@endphp
			{{-- One reading date for the whole page: almost every round is read on
				 one day. A row can still take its own date ("change" under its box). --}}
			<div class="pms-toolbar pc-toolbar">
				{{-- The vessel picker lives in the PMS tab bar now (layouts.pms). --}}
				<input type="search" class="form-control pms-search" id="pc-search" placeholder="Search components…" aria-label="Search counters">
				@if($canEdit && $ownMeter->isNotEmpty())
				<label class="pc-date-all">Reading date
					<input type="date" class="form-control form-control-sm" id="pc-date-all" value="{{ $today }}" max="{{ $today }}">
				</label>
				@endif
				<span class="spacer"></span>
				@if($sharedCount)
				<label class="pc-show-shared"><input type="checkbox" id="pc-show-shared"> Show {{ $sharedCount }} sharing a meter</label>
				@endif
				<span class="pms-muted pc-count">{{ $ownMeter->count() }} {{ \Illuminate\Support\Str::plural('counter', $ownMeter->count()) }}</span>
			</div>

			@if($canEdit)
			<p class="pms-note pc-note">Type the meter total for each counter you read, then <strong>Save</strong>. Empty rows are skipped. A reading that breaks a rule (lower than before, over 24 h a day, two on one date) turns red; the rest still save.</p>
			@else
			<p class="pms-note"><i class="fas fa-eye"></i> View only &mdash; readings are entered on board.</p>
			@endif

			@if($counters->isEmpty())
			<p class="pms-location-empty">No component on {{ $vessel->name }} has a running-hour counter. Tick "Has running-hour counter" on a component to list it here.</p>
			@else
			<div class="table-responsive pc-wrap">
				<table class="table table-sm pp-table pc-table" id="pc-table">
					<thead>
						<tr>
							<th>Component</th>
							<th>Last reading</th>
							@if($canEdit)
							<th class="pc-new-col">New RH</th>
							@endif
						</tr>
					</thead>
					<tbody>
						@php $currentLocation = null; @endphp
						@foreach($counters as $c)
						@if($c['location'] !== $currentLocation)
						@php $currentLocation = $c['location']; @endphp
						<tr class="pc-location"><td colspan="{{ $canEdit ? 3 : 2 }}">{{ $currentLocation }}</td></tr>
						@endif
						<tr data-id="{{ $c['id'] }}" data-last="{{ $c['last_value'] }}" data-last-date="{{ $c['last_date'] }}" data-dependent="{{ $c['dependent'] ? 1 : 0 }}"
							data-search="{{ mb_strtolower($c['path'].' '.$c['name']) }}"
							class="{{ $c['inactive'] ? 'pc-inactive' : '' }} {{ $c['dependent'] ? 'pc-shared' : '' }}">
							<td class="pc-comp">
								<a href="{{ route('pms.readings.index', $c['id']) }}" class="pc-name">{{ $c['name'] }}</a>
								@if($c['inactive'])<span class="pms-flag pms-flag-inactive">Inactive</span>@endif
								@if($c['path'])<span class="pp-sub">{{ $c['path'] }}</span>@endif
							</td>
							<td class="pc-last">
								@if($c['dependent'])
								<span class="pms-muted">Uses the meter of {{ $c['parent_name'] }}</span>
								@elseif($c['last_value'] !== null)
								<strong>{{ number_format($c['last_value'], 1) }} h</strong>
								<span class="pp-sub"><span class="pc-last-date">{{ \Carbon\Carbon::parse($c['last_date'])->format('d M Y') }}</span><span class="pc-avg">{{ $c['per_day'] !== null ? ' · '.number_format($c['per_day'], 1).' h/day' : '' }}</span></span>
								@else
								<span class="pms-muted">No reading yet</span>
								@endif
							</td>
							@if($canEdit)
							<td class="pc-new">
								@if(! $c['dependent'])
								<div class="pc-entry">
									<input type="number" inputmode="decimal" class="form-control form-control-sm pc-value" min="0" step="0.1"
										placeholder="{{ $c['last_value'] !== null ? 'over '.number_format($c['last_value'], 1) : 'Meter total' }}"
										aria-label="New RH for {{ $c['name'] }}">
									<span class="pc-unit">h</span>
								</div>
								<div class="pc-meta">
									<span class="pc-hint"></span>
									<span class="pc-when">on <button type="button" class="pc-date-link" aria-label="Change the reading date for {{ $c['name'] }}">today</button></span>
									<input type="date" class="form-control form-control-sm pc-date pms-hidden" value="{{ $today }}" max="{{ $today }}" aria-label="Reading date for {{ $c['name'] }}">
								</div>
								<div class="pc-result"></div>
								@endif
							</td>
							@endif
						</tr>
						@endforeach
					</tbody>
				</table>
			</div>
			<p class="pms-location-empty pms-hidden" id="pc-no-match">No counter matches your search.</p>
			@if($canEdit)
			{{-- Stays in view at the bottom of the screen while readings are waiting. --}}
			<div class="pc-savebar">
				<span class="pc-pending pms-muted">No readings entered yet</span>
				<button type="button" class="btn btn-primary pc-save"><i class="fas fa-save"></i> Save</button>
			</div>
			@endif
			@endif
		</div>
	</div>
</div>
@endsection

@section('home-js')
<style>
.pc-toolbar{ flex-wrap:wrap; gap:8px 12px; }
.pc-date-all{ display:flex; align-items:center; gap:8px; margin:0; font-size:13px; color:var(--srd-muted); white-space:nowrap; }
.pc-date-all input{ width:auto; }
.pc-show-shared{ display:flex; align-items:center; gap:6px; margin:0; font-size:13px; color:var(--srd-muted); white-space:nowrap; cursor:pointer; }
.pc-count{ font-size:13px; white-space:nowrap; }
.pc-note{ margin-bottom:12px; }

.pc-table{ margin-bottom:0; }
.pc-table td{ vertical-align:top; padding:8px 10px; border-top:1px solid var(--srd-border-soft); }
.pc-table thead th{ border-bottom:1px solid var(--srd-border); font-size:12px; color:var(--srd-muted); font-weight:600; }
.pc-location td{ background:var(--srd-surface); font-size:11.5px; font-weight:700; letter-spacing:.07em; text-transform:uppercase; color:var(--srd-muted); padding:6px 10px; }
.pc-name{ font-weight:600; color:var(--srd-ink); }
.pc-inactive .pc-name{ color:var(--srd-muted); }
.pc-last strong{ font-variant-numeric:tabular-nums; }
.pc-new-col{ width:260px; }
.pc-entry{ display:flex; align-items:center; gap:6px; }
.pc-entry .pc-value{ max-width:160px; font-variant-numeric:tabular-nums; }
.pc-unit{ font-size:12px; color:var(--srd-muted); }
.pc-meta{ display:flex; flex-wrap:wrap; align-items:center; gap:2px 8px; margin-top:3px; font-size:11.5px; color:var(--srd-muted); min-height:16px; }
.pc-hint{ font-variant-numeric:tabular-nums; color:var(--srd-ink); }
.pc-hint.bad{ color:var(--srd-danger); }
.pc-date-link{ background:none; border:0; padding:0; color:var(--srd-primary, #007184); text-decoration:underline dotted; font-size:inherit; cursor:pointer; }
.pc-meta .pc-date{ width:auto; height:28px; font-size:12px; }
.pc-result{ font-size:12px; margin-top:2px; }
.pc-result:empty{ display:none; }

/* rows that share another component's meter: hidden until asked for,
   then one quiet line each */
.pc-shared{ display:none; }
.pc-with-shared .pc-shared{ display:table-row; }
.pc-shared td{ padding-top:4px; padding-bottom:4px; font-size:12.5px; }
.pc-shared .pc-name{ font-weight:500; color:var(--srd-muted); }
.pc-shared .pp-sub{ display:none; }

tr.pc-filled td{ background:#f3f8f7; }
tr.pc-error td{ background:var(--srd-danger-tint); }
tr.pc-saved td{ background:var(--srd-success-tint); }

.pc-savebar{
	position:sticky; bottom:0; z-index:5; display:flex; align-items:center; justify-content:flex-end; gap:12px;
	margin:0 -20px -20px; padding:10px 20px; background:#fff; border-top:1px solid var(--srd-border);
}
.pc-pending{ font-size:13px; }
.pc-savebar.has-pending .pc-pending{ color:var(--srd-ink); font-weight:600; }

/* Phones: each counter is a two-line block - name and last reading on top,
   the RH box under it - so nothing needs a sideways scroll. */
@media (max-width:575.98px){
	.pc-note{ display:none; }
	.pc-date-all{ flex:1 1 100%; justify-content:space-between; }
	.pc-table thead{ display:none; }
	.pc-table, .pc-table tbody{ display:block; }
	.pc-table tr[data-id]{ display:grid; grid-template-columns:minmax(0,1fr) auto; gap:2px 12px; padding:10px 2px; border-top:1px solid var(--srd-border-soft); }
	.pc-table tr[data-id] td{ display:block; border:0; padding:0; }
	.pc-table .pc-last{ text-align:right; font-size:13px; }
	.pc-table .pc-new{ grid-column:1 / -1; margin-top:6px; }
	.pc-table .pc-new:empty{ display:none; }
	.pc-entry .pc-value{ max-width:none; flex:1 1 auto; height:40px; font-size:16px; }
	.pc-table tr.pc-location{ display:block; }
	.pc-table tr.pc-location td{ display:block; }
	/* the row is a grid here, so colour the row, not each cell */
	.pc-table tr.pc-filled{ background:#f3f8f7; }
	.pc-table tr.pc-error{ background:var(--srd-danger-tint); }
	.pc-table tr.pc-saved{ background:var(--srd-success-tint); }
	.pc-table tr[data-id] td{ background:transparent !important; }
	.pc-shared{ display:none !important; }
	.pc-with-shared .pc-shared{ display:grid !important; }
	.pc-savebar{ margin:0 -16px -16px; padding:10px 16px; }
	.pc-savebar .btn{ min-height:40px; }
}
</style>
<script>
$(function () {
	var months = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
	var today = @json(now()->toDateString());
	function fmtDate(iso) { var p = iso.split('-'); return parseInt(p[2], 10) + ' ' + months[parseInt(p[1], 10) - 1] + ' ' + p[0]; }
	function fmtH(v) { return Number(v).toLocaleString(undefined, { minimumFractionDigits: 1, maximumFractionDigits: 1 }); }
	function esc(t) { return $('<div>').text(t == null ? '' : String(t)).html(); }
	var $table = $('#pc-table');

	// ---- search, and the "sharing a meter" toggle ----
	function filter() {
		var q = $.trim($('#pc-search').val()).toLowerCase(), shared = $('#pc-show-shared').is(':checked'), any = false;
		$table.toggleClass('pc-with-shared', shared);
		$table.find('tbody tr[data-id]').each(function () {
			var isShared = $(this).attr('data-dependent') === '1';
			var hit = (!q || ($(this).attr('data-search') || '').indexOf(q) !== -1);
			$(this).toggleClass('pms-hidden', !hit);
			any = any || (hit && (shared || !isShared));
		});
		// A location heading shows while any of its rows does.
		$table.find('tbody tr.pc-location').each(function () {
			var $rows = $(this).nextUntil('.pc-location').not('.pms-hidden');
			if (!shared) { $rows = $rows.not('.pc-shared'); }
			$(this).toggleClass('pms-hidden', $rows.length === 0);
		});
		$('#pc-no-match').toggleClass('pms-hidden', any);
	}
	$('#pc-search').on('input', filter);
	$('#pc-show-shared').on('change', filter);

	// ---- dates: one for the page, a row may take its own ----
	function dateLabel($row) {
		var d = $row.find('.pc-date').val();
		$row.find('.pc-date-link').text(d === today ? 'today' : fmtDate(d));
	}
	$('#pc-date-all').on('change', function () {
		var d = $(this).val() || today;
		$table.find('tr[data-id]').each(function () {
			var $row = $(this);
			// shared-meter rows have no date box; rows given their own date keep it
			if (!$row.find('.pc-date').length || $row.attr('data-own-date')) { return; }
			$row.find('.pc-date').val(d);
			dateLabel($row);
			hint($row);
		});
	});
	$table.on('click', '.pc-date-link', function () {
		var $row = $(this).closest('tr');
		$(this).closest('.pc-when').addClass('pms-hidden');
		$row.find('.pc-date').removeClass('pms-hidden').trigger('focus');
	});
	$table.on('change', '.pc-date', function () {
		var $row = $(this).closest('tr');
		$row.attr('data-own-date', '1');
		dateLabel($row);
	});
	$table.on('blur', '.pc-date', function () {
		var $row = $(this).closest('tr');
		$(this).addClass('pms-hidden');
		$row.find('.pc-when').removeClass('pms-hidden');
	});

	// ---- as a value is typed: how much it adds, and the rate ----
	function hint($row) {
		var $h = $row.find('.pc-hint').removeClass('bad').text('');
		var v = parseFloat($row.find('.pc-value').val()), last = parseFloat($row.attr('data-last')), lastDate = $row.attr('data-last-date');
		if (isNaN(v) || isNaN(last) || !lastDate) { return; }
		var days = Math.round((new Date($row.find('.pc-date').val()) - new Date(lastDate)) / 86400000);
		var diff = v - last;
		if (diff < 0) { $h.addClass('bad').text('Lower than the last reading'); return; }
		$h.text('+' + fmtH(diff) + ' h' + (days > 0 ? ' · ' + fmtH(diff / days) + ' h/day' : ''));
		if (days > 0 && diff / days > 24) { $h.addClass('bad').text($h.text() + ' (over 24)'); }
	}

	// ---- how many are waiting, on the Save buttons ----
	function pending() {
		var n = $table.find('.pc-value').filter(function () { return $.trim(this.value) !== ''; }).length;
		$('.pc-savebar').toggleClass('has-pending', n > 0);
		$('.pc-pending').text(n ? n + ' ' + (n === 1 ? 'reading' : 'readings') + ' to save' : 'No readings entered yet');
		$('.pc-save').html('<i class="fas fa-save"></i> ' + (n ? 'Save ' + n : 'Save'));
		return n;
	}

	$table.on('input change', '.pc-value, .pc-date', function () {
		var $row = $(this).closest('tr');
		$row.removeClass('pc-error pc-saved').find('.pc-result').empty();
		$row.toggleClass('pc-filled', $.trim($row.find('.pc-value').val()) !== '');
		hint($row);
		pending();
	});

	// Enter moves to the next counter's box instead of submitting anything.
	$table.on('keydown', '.pc-value', function (e) {
		if (e.key !== 'Enter') { return; }
		e.preventDefault();
		var $all = $table.find('.pc-value:visible'), i = $all.index(this);
		if (i > -1 && i < $all.length - 1) { $all.eq(i + 1).trigger('focus'); } else { $('.pc-savebar .pc-save').trigger('focus'); }
	});

	$('.pc-save').on('click', function () {
		var payload = { _token: '{{ csrf_token() }}', vessel_id: @json($vessel->id), readings: {} }, n = 0;
		$table.find('tbody tr[data-id]').each(function () {
			var $v = $(this).find('.pc-value');
			if (!$v.length) { return; }
			var v = $.trim($v.val());
			if (v === '') { return; }
			payload.readings[$(this).attr('data-id')] = { reading_date: $(this).find('.pc-date').val(), value: v };
			n++;
		});
		if (!n) { toastr.info('Enter a New RH on at least one row.'); return; }

		var $btns = $('.pc-save').prop('disabled', true);
		$.post('{{ route('pms.counters.store') }}', payload)
			.done(function (res) { apply(res); toastr.success(res.message); })
			.fail(function (xhr) {
				var res = xhr.responseJSON || {};
				if (res.saved) { apply(res); toastr.error(res.message); return; }
				toastr.error((res.errors && Object.values(res.errors)[0][0]) || res.message || 'Something went wrong.');
			})
			.always(function () { $btns.prop('disabled', false); pending(); });
	});

	function apply(res) {
		$.each(res.saved || [], function (_, id) {
			var $row = $table.find('tr[data-id="' + id + '"]'), r = res.rows[id];
			$row.removeClass('pc-error pc-filled').addClass('pc-saved').attr('data-last', r.last_value).attr('data-last-date', r.last_date);
			$row.find('.pc-last').html('<strong>' + fmtH(r.last_value) + ' h</strong><span class="pp-sub"><span class="pc-last-date">' + fmtDate(r.last_date) + '</span><span class="pc-avg">' + (r.per_day === null ? '' : ' · ' + fmtH(r.per_day) + ' h/day') + '</span></span>');
			$row.find('.pc-value').val('').attr('placeholder', 'over ' + fmtH(r.last_value));
			$row.find('.pc-hint').text('');
			$row.find('.pc-result').html('<span class="text-success"><i class="fas fa-check"></i> Saved</span>');
		});
		$.each(res.errors || {}, function (id, message) {
			var $row = $table.find('tr[data-id="' + id + '"]');
			$row.removeClass('pc-saved').addClass('pc-error').find('.pc-result').html('<span class="text-danger">' + esc(message) + '</span>');
		});
		var $firstError = $table.find('tr.pc-error').first();
		if ($firstError.length) { $firstError[0].scrollIntoView({ block: 'center' }); }
	}

	filter();
	pending();
});
</script>
@endsection
