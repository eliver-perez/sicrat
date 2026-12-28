<section class="territory territory-explorer" data-territory-explorer
    data-context="<?= escape_html(implode(':',$territoryContext)) ?>">
    <header class="territory-heading">
        <h1><i data-lucide="map" aria-hidden="true"></i>Territorio</h1>
    </header>
    <div data-territory-content></div>
</section>
<?php require_once __DIR__.'/../persons/detail.php'; ?>
<script src="<?= escape_html(asset('js/phase3.js')); ?>"></script>
<?php require_once __DIR__.'/../persons/map-assets.php'; ?>
<?php require_once __DIR__.'/assets.php'; ?>
<script>
    var homeURL;
    var currentLink = <?= json_script(base_url('territory')); ?>;
    function InitializeValues(url) {
        homeURL = url;
        window.SicratTerritory.start();
        if (window.InitializePersonIdentity) InitializePersonIdentity();
    }
</script>
