<?php
defined('MOODLE_INTERNAL') || die();

// Mostrar el menú solo a quienes tengan capacidad para gestionarlo.
if (has_capability('local/mai:manage', context_system::instance())) {

    // 1. Categoría "MAI" dentro de Reportes.
    $ADMIN->add('reports', new admin_category(
        'mai_category',
        get_string('pluginname', 'local_mai')
    ));

    // 2. Página principal del plugin.
    $ADMIN->add('mai_category', new admin_externalpage(
        'adminmai',
        get_string('dashboard', 'local_mai'),
        new moodle_url('/local/mai/index.php'),
        'local/mai:manage'
    ));

    // Si tienes más páginas, aquí se agregan:
    // $ADMIN->add('mai_category', $page);
}
