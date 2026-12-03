<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use PosAdmin\Service\AdminSaasService;

function expectPublicOffer(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$monthly = AdminSaasService::publicOfferPrices(87000, 957000, 'MENSUAL');
expectPublicOffer(
    $monthly['precio_cobrado'] === 87000.0 && $monthly['precio_equivalente_mensual'] === 87000.0,
    'OFERTA_MENSUAL_DEBE_USAR_PRECIO_REAL_DEL_PLAN'
);
$annual = AdminSaasService::publicOfferPrices(87000, 957000, 'ANUAL');
expectPublicOffer(
    $annual['precio_cobrado'] === 957000.0 && $annual['precio_equivalente_mensual'] === 79750.0,
    'OFERTA_ANUAL_DEBE_DERIVAR_EQUIVALENTE_MENSUAL_EN_BACKEND'
);

$normalizeOffers = new ReflectionMethod(AdminSaasService::class, 'normalizePublicOffers');
$normalizedOffers = $normalizeOffers->invoke(new AdminSaasService(), [
    'MENSUAL' => [
        'emisiones_facturacion_electronica' => 300,
        'beneficio_emisiones' => [
            'titulo' => '300 emisiones mensuales',
            'descripcion' => 'Ayuda mensual para el plan.',
            'icono' => 'receipt_long',
        ],
        'activa_publicamente' => true,
    ],
    'ANUAL' => [
        'emisiones_facturacion_electronica' => 3600,
        'beneficio_emisiones' => [
            'titulo' => '3.600 emisiones anuales',
            'descripcion' => 'Ayuda anual para el plan.',
            'icono' => 'receipt_long',
        ],
        'activa_publicamente' => true,
    ],
]);
expectPublicOffer(
    $normalizedOffers[0]['emisiones_facturacion_electronica'] === 300
    && $normalizedOffers[0]['beneficio_emisiones']['titulo'] === '300 emisiones mensuales'
    && $normalizedOffers[0]['beneficio_emisiones']['descripcion'] === 'Ayuda mensual para el plan.'
    && $normalizedOffers[0]['beneficio_emisiones']['icono'] === 'receipt_long',
    'OFERTA_MENSUAL_DEBE_GUARDAR_CANTIDAD_Y_AYUDA_EDITORIAL'
);
expectPublicOffer(
    $normalizedOffers[1]['emisiones_facturacion_electronica'] === 3600
    && $normalizedOffers[1]['beneficio_emisiones']['titulo'] === '3.600 emisiones anuales'
    && $normalizedOffers[1]['beneficio_emisiones']['descripcion'] === 'Ayuda anual para el plan.'
    && $normalizedOffers[1]['beneficio_emisiones']['icono'] === 'receipt_long',
    'OFERTA_ANUAL_DEBE_GUARDAR_CANTIDAD_Y_AYUDA_EDITORIAL'
);

try {
    AdminSaasService::publicOfferPrices(87000, 957000, 'TRIMESTRAL');
    throw new RuntimeException('CICLO_PUBLICO_INVALIDO_DEBIA_RECHAZARSE');
} catch (InvalidArgumentException $e) {
    expectPublicOffer($e->getMessage() === 'OFERTA_PUBLICA_CICLO_INVALIDO', 'CODIGO_CICLO_PUBLICO_INVALIDO');
}

$root = dirname(__DIR__);
$migration = (string)file_get_contents($root . '/database/manual/2026-11-26_saas_plan_public_familias_ofertas.sql');
$featureMigration = (string)file_get_contents($root . '/database/manual/2026-11-30_saas_funciones_publicas_catalogo.sql');
$service = (string)file_get_contents($root . '/src/Service/AdminSaasService.php');
$controller = (string)file_get_contents($root . '/src/Controller/AdminSaasController.php');
$routes = (string)file_get_contents($root . '/public/index.php');

foreach ([
    'admin.saas_plan_familia_publica',
    'admin.saas_plan_oferta_publica',
    'id_familia_publica',
    "('MENSUAL', 'ANUAL')",
    'emisiones_facturacion_electronica',
    'beneficio_emisiones_titulo',
    'beneficio_emisiones_descripcion',
    'beneficio_emisiones_icono',
] as $required) {
    expectPublicOffer(str_contains($migration, $required), 'MIGRACION_OFERTA_PUBLICA_INCOMPLETA_' . $required);
}
expectPublicOffer(
    str_contains($service, 'FALLBACK_PUBLIC_FAMILY')
    && str_contains($service, 'publicOffers')
    && str_contains($service, 'normalizePublicOffers')
    && str_contains($service, 'assertOffersDoNotPromiseUnavailableFiscalNotes')
    && str_contains($service, 'OFERTA_PUBLICA_NOTAS_FISCALES_NO_INCLUIDAS')
    && str_contains($service, 'SAAS_PLAN_PUBLIC_PROFILE_SAVE'),
    'PERFIL_PUBLICO_DEBE_DEVOLVER_FAMILIA_RESPALDO_Y_OFERTAS'
);
expectPublicOffer(
    str_contains($controller, 'listPublicFamilies')
    && str_contains($routes, "'/admin/saas/familias-publicas'")
    && str_contains($routes, 'requireAdmin();'),
    'CATALOGO_DE_FAMILIAS_DEBE_SER_SOLO_ADMINISTRATIVO'
);
expectPublicOffer(
    !str_contains($migration, 'fiscal_cupo_')
    && !str_contains($migration, 'empresa_modulo')
    && !str_contains($migration, 'empresa_permiso')
    && !str_contains($migration, 'empresa_capacidad'),
    'OFERTAS_PUBLICAS_NO_DEBEN_ASIGNAR_CUPOS_NI_ALTERAR_ENTITLEMENTS'
);
$updateBranch = substr($service, (int)strpos($service, 'if ($idPlan !== null) {'), (int)strpos($service, '} else {', (int)strpos($service, 'if ($idPlan !== null) {')) - (int)strpos($service, 'if ($idPlan !== null) {'));
$insertBranchStart = (int)strpos($service, '} else {', (int)strpos($service, 'if ($idPlan !== null) {'));
$insertBranchEnd = (int)strpos($service, '$row = $st->fetch', $insertBranchStart);
$insertBranch = substr($service, $insertBranchStart, $insertBranchEnd - $insertBranchStart);
expectPublicOffer(
    str_contains($updateBranch, "\$params[':familia_publica_provided']")
    && str_contains($updateBranch, 'CASE')
    && !str_contains($insertBranch, ':familia_publica_provided'),
    'INSERT_DE_PLAN_NO_DEBE_ENVIAR_PARAMETRO_DE_FAMILIA_SOLO_DE_UPDATE'
);

$normalizeBenefits = new ReflectionMethod(AdminSaasService::class, 'normalizePublicBenefits');
$normalizedBenefits = $normalizeBenefits->invoke(new AdminSaasService(), [[
    'id_funcion_publica' => 42,
    'codigo_capacidad' => null,
    'titulo' => 'Funcion importada',
    'descripcion' => 'Texto particular del plan.',
    'icono' => 'check_circle',
    'incluido' => true,
    'orden' => 10,
]]);
expectPublicOffer(
    $normalizedBenefits[0]['id_funcion_publica'] === 42,
    'BENEFICIO_IMPORTADO_DEBE_CONSERVAR_REFERENCIA_DE_CATALOGO'
);
try {
    $normalizeBenefits->invoke(new AdminSaasService(), [[
        'id_funcion_publica' => 42,
        'titulo' => 'Primera',
    ], [
        'id_funcion_publica' => 42,
        'titulo' => 'Duplicada',
    ]]);
    throw new RuntimeException('FUNCION_IMPORTADA_DUPLICADA_DEBIA_RECHAZARSE');
} catch (InvalidArgumentException $e) {
    expectPublicOffer($e->getMessage() === 'BENEFICIO_PUBLICO_FUNCION_DUPLICADA', 'CODIGO_DE_DUPLICADO_DE_FUNCION_PUBLICA');
}
foreach ([
    'admin.saas_funcion_publica',
    'id_funcion_publica',
    'uq_saas_plan_beneficio_funcion_publica',
    'UPDATE admin.saas_plan_beneficio b',
    'No aplica en tenants',
] as $required) {
    expectPublicOffer(str_contains($featureMigration, $required), 'MIGRACION_CATALOGO_FUNCIONES_INCOMPLETA_' . $required);
}
expectPublicOffer(
    str_contains($service, 'listAvailablePublicFeatures')
    && str_contains($service, 'importPlanPublicFeatures')
    && str_contains($service, 'SAAS_PLAN_PUBLIC_FEATURES_IMPORT')
    && str_contains($controller, 'listAvailablePlanPublicFeatures')
    && str_contains($routes, '/publico/funciones-disponibles')
    && str_contains($routes, '/publico/funciones'),
    'CATALOGO_FUNCIONES_PUBLICAS_DEBE_TENER_CONTRATO_ADMIN_PROTEGIDO'
);
expectPublicOffer(
    !str_contains($featureMigration, 'empresa_modulo')
    && !str_contains($featureMigration, 'empresa_permiso')
    && !str_contains($featureMigration, 'empresa_capacidad'),
    'CATALOGO_FUNCIONES_PUBLICAS_NO_DEBE_ALTERAR_ENTITLEMENTS'
);

echo "Ofertas publicas por ciclo: OK\n";
