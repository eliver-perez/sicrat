<script data-admin="<?= \App\Core\Auth::isSuperAdmin() ? '1' : '0' ?>" data-api="<?= escape_html(base_url('api/geography')) ?>" src="<?= escape_html(asset('js/geography.js')) ?>"></script>
