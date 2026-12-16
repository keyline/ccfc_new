<div class="recovery-date-filter">
    <div>
        <label for="{{ $prefix }}-period">Check period</label>
        <select id="{{ $prefix }}-period" class="form-control recovery-period">
            <option value="today">Today</option>
            <option value="month" selected>Last 30 days</option>
            <option value="custom">Custom dates</option>
        </select>
    </div>
    <div>
        <label for="{{ $prefix }}-date-from">From (IST)</label>
        <input id="{{ $prefix }}-date-from" type="date" name="date_from" class="form-control" required
            value="{{ \Carbon\Carbon::now('Asia/Kolkata')->subDays(29)->toDateString() }}" max="{{ \Carbon\Carbon::now('Asia/Kolkata')->toDateString() }}">
    </div>
    <div>
        <label for="{{ $prefix }}-date-to">To (IST)</label>
        <input id="{{ $prefix }}-date-to" type="date" name="date_to" class="form-control" required
            value="{{ \Carbon\Carbon::now('Asia/Kolkata')->toDateString() }}" max="{{ \Carbon\Carbon::now('Asia/Kolkata')->toDateString() }}">
    </div>
</div>
