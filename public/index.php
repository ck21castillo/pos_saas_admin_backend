<?php
declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../src/Middleware/requireAdmin.php';

use Dotenv\Dotenv;
use PosAdmin\Core\ProductionSecurityConfig;
use PosAdmin\Core\RequestSecurityPolicy;
use PosAdmin\Core\Response;
use PosAdmin\Controller\HealthController;
use PosAdmin\Controller\AdminTenantHealthController;
use PosAdmin\Controller\AdminDashboardController;
use PosAdmin\Controller\AdminAuditController;
use PosAdmin\Controller\AdminAuthController;
use PosAdmin\Controller\AdminSaasController;
use PosAdmin\Controller\AdminEmpresaController;
use PosAdmin\Controller\AdminEmpresaUsuarioController;
use PosAdmin\Controller\AdminEmpresaModuloController;
use PosAdmin\Controller\AdminEmpresaPermisoController;
use PosAdmin\Controller\AdminEmpresaEntitlementController;
use PosAdmin\Controller\AdminEmpresaCommercialController;
use PosAdmin\Controller\AdminFiscalCupoController;
use PosAdmin\Controller\InternalFiscalCupoController;
use PosAdmin\Controller\AdminEmpresaConfiguracionController;
use PosAdmin\Controller\AdminCategoriaNegocioController;
use PosAdmin\Controller\AdminInventoryImportController;
use PosAdmin\Controller\AdminOnboardingController;
use PosAdmin\Controller\AdminHelpController;
use PosAdmin\Controller\AdminNotificationController;
use PosAdmin\Controller\LandingAnalyticsController;
use function PosAdmin\Middleware\requireAdmin as requireAdminMiddleware;

$dotenv = Dotenv::createImmutable(dirname(__DIR__));
$dotenv->safeLoad();

if (ProductionSecurityConfig::validationError() !== null) {
  Response::error('SERVER_SECURITY_MISCONFIGURED', 503);
}

$requestPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$route = rawurldecode($requestPath);
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

// ======= Normalizar ruta quitando la carpeta public actual =======
$scriptName = rawurldecode(str_replace('\\', '/', $_SERVER['SCRIPT_NAME'] ?? ''));
$scriptDir = rtrim(str_replace('\\', '/', dirname($scriptName)), '/');
if ($scriptDir !== '' && $scriptDir !== '/' && strpos($route, $scriptDir) === 0) {
  $route = substr($route, strlen($scriptDir));
}
if (strpos($route, '/index.php') === 0) {
  $route = substr($route, strlen('/index.php'));
}
$route = $route === '' ? '/' : $route;
// ====================== CORS (basico por ahora) ======================
header('Access-Control-Allow-Credentials: true');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Bersano-Internal-Key');
header('Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS');

// OJO: con cookies HttpOnly + navegador, NO puede ser "*" con credentials.
// Puedes ampliar origenes con CORS_ALLOWED_ORIGINS="https://dominio1.com,https://dominio2.com"
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if ($origin && RequestSecurityPolicy::isAllowedOrigin($origin)) {
  header("Access-Control-Allow-Origin: $origin");
  header('Vary: Origin'); // recomendado
}

if ($method === 'OPTIONS') {
  http_response_code(204);
  exit;
}

// La analitica publica no usa cookies. Las demas mutaciones deben venir de un
// origen permitido cuando el navegador incluya el encabezado Origin.
if (in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true) && $route !== '/analytics/landing-visit') {
  RequestSecurityPolicy::assertTrustedOriginForMutation();
}

// ====================== Helpers ======================

/**
 * Auth del SuperAdmin (estilo POS): valida cookie JWT + estado en BD,
 * e inyecta adminId/adminEmail en $_REQUEST.
 */
function requireAdmin(): void
{
  $admin = requireAdminMiddleware();
  $_REQUEST['adminId'] = (int)$admin['id_superadmin'];
  $_REQUEST['adminEmail'] = (string)$admin['email'];
}

// ====================== Body JSON ======================
$body = [];
if (in_array($method, ['POST', 'PUT', 'PATCH'], true)) {
  if (RequestSecurityPolicy::isJsonRequest()) {
    $maxJsonBytes = RequestSecurityPolicy::jsonBodyLimitBytes();
    if (RequestSecurityPolicy::declaredBodyExceeds($maxJsonBytes)) {
      Response::error('REQUEST_BODY_TOO_LARGE', 413);
    }

    $raw = (string)file_get_contents('php://input', false, null, 0, $maxJsonBytes + 1);
    if (strlen($raw) > $maxJsonBytes) {
      Response::error('REQUEST_BODY_TOO_LARGE', 413);
    }
    $decoded = json_decode($raw, true);
    if ($raw !== '' && !is_array($decoded)) {
      Response::error('REQUEST_BODY_INVALID', 400);
    }
    if (is_array($decoded)) {
      $body = $decoded;
    }
  }
}

// ====================== ROUTES ======================

// Health
if ($route === '/health' && $method === 'GET') {
  (new HealthController())->ping();
  exit;
}

// Canal interno servidor-a-servidor de cupos fiscales. No usa JWT/cookies:
// exige exclusivamente X-Bersano-Internal-Key y nunca se expone al tenant.
if ($route === '/internal/fiscal-cupos/reservas' && $method === 'POST') {
  (new InternalFiscalCupoController())->reserve($body);
  exit;
}
if (preg_match('#^/internal/fiscal-cupos/reservas/(\d+)/consumir$#', $route, $m) && $method === 'POST') {
  (new InternalFiscalCupoController())->consume((int)$m[1], $body);
  exit;
}
if (preg_match('#^/internal/fiscal-cupos/reservas/(\d+)/dian/aceptado$#', $route, $m) && $method === 'POST') {
  (new InternalFiscalCupoController())->dianAccepted((int)$m[1], $body);
  exit;
}
if (preg_match('#^/internal/fiscal-cupos/reservas/(\d+)/liberar$#', $route, $m) && $method === 'POST') {
  (new InternalFiscalCupoController())->release((int)$m[1], $body);
  exit;
}
if (preg_match('#^/internal/fiscal-cupos/reservas/(\d+)/remoto/enviado$#', $route, $m) && $method === 'POST') {
  (new InternalFiscalCupoController())->remoteSendStarted((int)$m[1], $body);
  exit;
}
if (preg_match('#^/internal/fiscal-cupos/reservas/(\d+)/remoto/no-aceptado$#', $route, $m) && $method === 'POST') {
  (new InternalFiscalCupoController())->remoteNotAccepted((int)$m[1], $body);
  exit;
}
if (preg_match('#^/internal/fiscal-cupos/reservas/(\d+)/remoto/aceptado$#', $route, $m) && $method === 'POST') {
  (new InternalFiscalCupoController())->remoteReservationAccepted((int)$m[1], $body);
  exit;
}
if (preg_match('#^/internal/fiscal-cupos/reservas/(\d+)/remoto/liberado$#', $route, $m) && $method === 'POST') {
  (new InternalFiscalCupoController())->remoteReleaseConfirmed((int)$m[1], $body);
  exit;
}
if (preg_match('#^/internal/empresas/(\d+)/fiscal-cupos/resumen$#', $route, $m) && $method === 'GET') {
  (new InternalFiscalCupoController())->summary((int)$m[1]);
  exit;
}

// Admin Auth (no requiere requireAdmin)
if ($route === '/admin/auth/login' && $method === 'POST') {
  (new AdminAuthController())->login($body);
  exit;
}
if ($route === '/admin/auth/me' && $method === 'GET') {
  (new AdminAuthController())->me();
  exit;
}
if ($route === '/admin/auth/reauth' && $method === 'POST') {
  (new AdminAuthController())->reauth($body);
  exit;
}
if ($route === '/admin/auth/otp/verify' && $method === 'POST') {
  (new AdminAuthController())->otpVerify($body);
  exit;
}
if ($route === '/admin/auth/otp/resend' && $method === 'POST') {
  (new AdminAuthController())->otpResend();
  exit;
}
if ($route === '/admin/auth/logout' && $method === 'POST') {
  (new AdminAuthController())->logout();
  exit;
}

// Tracking publico de visitas landing (sin auth)
if ($route === '/analytics/landing-visit' && $method === 'POST') {
  (new LandingAnalyticsController())->ingestVisit();
  exit;
}


// Dashboard inicial (PROTEGIDO)
if ($route === '/admin/dashboard' && $method === 'GET') {
  requireAdmin();
  (new AdminDashboardController())->summary();
  exit;
}

// Gestion SaaS / suscripciones (PROTEGIDO)
if ($route === '/admin/categorias-negocio' && $method === 'GET') {
  requireAdmin();
  (new AdminCategoriaNegocioController())->list();
  exit;
}
if ($route === '/admin/categorias-negocio' && $method === 'POST') {
  requireAdmin();
  (new AdminCategoriaNegocioController())->create($body);
  exit;
}
if (preg_match('#^/admin/categorias-negocio/(\d+)$#', $route, $m) && $method === 'PUT') {
  requireAdmin();
  (new AdminCategoriaNegocioController())->update((int)$m[1], $body);
  exit;
}

if ($route === '/admin/saas/planes' && $method === 'GET') {
  requireAdmin();
  (new AdminSaasController())->listPlans();
  exit;
}
if ($route === '/admin/saas/familias-publicas' && $method === 'GET') {
  requireAdmin();
  (new AdminSaasController())->listPublicFamilies();
  exit;
}
if ($route === '/admin/saas/familias-publicas' && $method === 'POST') {
  requireAdmin();
  (new AdminSaasController())->createPublicFamily($body);
  exit;
}
if (preg_match('#^/admin/saas/familias-publicas/(\d+)$#', $route, $m) && $method === 'PUT') {
  requireAdmin();
  (new AdminSaasController())->updatePublicFamily((int)$m[1], $body);
  exit;
}
if ($route === '/admin/saas/complementos' && $method === 'GET') {
  requireAdmin();
  (new AdminEmpresaCommercialController())->catalog();
  exit;
}
if (preg_match('#^/admin/saas/complementos/([A-Z0-9_]+)$#', $route, $m) && $method === 'PUT') {
  requireAdmin();
  (new AdminEmpresaCommercialController())->updateCatalog((string)$m[1], $body);
  exit;
}
if ($route === '/admin/saas/planes' && $method === 'POST') {
  requireAdmin();
  (new AdminSaasController())->createPlan($body);
  exit;
}
if (preg_match('#^/admin/saas/planes/(\d+)$#', $route, $m) && $method === 'PUT') {
  requireAdmin();
  (new AdminSaasController())->updatePlan((int)$m[1], $body);
  exit;
}
if (preg_match('#^/admin/saas/planes/(\d+)/publico$#', $route, $m) && $method === 'GET') {
  requireAdmin();
  (new AdminSaasController())->showPlanPublicProfile((int)$m[1]);
  exit;
}
if (preg_match('#^/admin/saas/planes/(\d+)/publico/funciones-disponibles$#', $route, $m) && $method === 'GET') {
  requireAdmin();
  (new AdminSaasController())->listAvailablePlanPublicFeatures((int)$m[1]);
  exit;
}
if (preg_match('#^/admin/saas/planes/(\d+)/publico/funciones$#', $route, $m) && $method === 'POST') {
  requireAdmin();
  (new AdminSaasController())->importPlanPublicFeatures((int)$m[1], $body);
  exit;
}
if (preg_match('#^/admin/saas/planes/(\d+)/publico$#', $route, $m) && $method === 'PUT') {
  requireAdmin();
  (new AdminSaasController())->savePlanPublicProfile((int)$m[1], $body);
  exit;
}
if (preg_match('#^/admin/saas/planes/(\d+)/capacidades$#', $route, $m) && $method === 'GET') {
  requireAdmin();
  (new AdminSaasController())->showPlanCapabilities((int)$m[1]);
  exit;
}
if (preg_match('#^/admin/saas/planes/(\d+)/capacidades$#', $route, $m) && $method === 'PUT') {
  requireAdmin();
  (new AdminSaasController())->savePlanCapabilities((int)$m[1], $body);
  exit;
}
if ($route === '/admin/saas/sincronizaciones/reintentar' && $method === 'POST') {
  requireAdmin();
  (new AdminSaasController())->retryPendingSyncs($body);
  exit;
}
if ($route === '/admin/saas/canales-pago' && $method === 'GET') {
  requireAdmin();
  (new AdminSaasController())->listPaymentChannels();
  exit;
}
if ($route === '/admin/saas/canales-pago' && $method === 'POST') {
  requireAdmin();
  (new AdminSaasController())->createPaymentChannel($body);
  exit;
}
if (preg_match('#^/admin/saas/canales-pago/(\d+)$#', $route, $m) && $method === 'PUT') {
  requireAdmin();
  (new AdminSaasController())->updatePaymentChannel((int)$m[1], $body);
  exit;
}
if (preg_match('#^/admin/empresas/(\d+)/suscripcion$#', $route, $m) && $method === 'GET') {
  requireAdmin();
  (new AdminSaasController())->showCompanySubscription((int)$m[1]);
  exit;
}
if (preg_match('#^/admin/empresas/(\d+)/suscripcion$#', $route, $m) && $method === 'PUT') {
  requireAdmin();
  (new AdminSaasController())->saveCompanySubscription((int)$m[1], $body);
  exit;
}
if (preg_match('#^/admin/empresas/(\d+)/suscripcion/capacidades/([A-Z0-9_]+)$#', $route, $m) && $method === 'PUT') {
  requireAdmin();
  (new AdminSaasController())->saveCompanyCapabilityException((int)$m[1], (string)$m[2], $body);
  exit;
}
if (preg_match('#^/admin/empresas/(\d+)/suscripcion/pagos$#', $route, $m) && $method === 'POST') {
  requireAdmin();
  (new AdminSaasController())->registerPayment((int)$m[1], $body);
  exit;
}
if (preg_match('#^/admin/empresas/(\d+)/suscripcion/suspender$#', $route, $m) && $method === 'PATCH') {
  requireAdmin();
  (new AdminSaasController())->suspendCompany((int)$m[1], $body);
  exit;
}
if (preg_match('#^/admin/empresas/(\d+)/suscripcion/reactivar$#', $route, $m) && $method === 'PATCH') {
  requireAdmin();
  (new AdminSaasController())->reactivateCompany((int)$m[1]);
  exit;
}
if (preg_match('#^/admin/empresas/(\d+)/suscripcion/extender-prueba$#', $route, $m) && $method === 'POST') {
  requireAdmin();
  (new AdminSaasController())->extendTrial((int)$m[1], $body);
  exit;
}
// Audit log (PROTEGIDO)
if ($route === '/admin/audit-log' && $method === 'GET') {
  requireAdmin();
  (new AdminAuditController())->list();
  exit;
}
// Tenant health (PROTEGIDO)
if ($route === '/admin/tenant-health' && $method === 'GET') {
  requireAdmin();
  (new AdminTenantHealthController())->list();
  exit;
}

if (preg_match('#^/admin/tenant-health/(\d+)$#', $route, $m) && $method === 'GET') {
  requireAdmin();
  (new AdminTenantHealthController())->show((int)$m[1]);
  exit;
}

// Cupos fiscales Laravel (interno, protegido; no se expone a tenant).
if ($route === '/admin/fiscal/cupos/resumen' && $method === 'GET') {
  requireAdmin();
  (new AdminFiscalCupoController())->summary();
  exit;
}
if ($route === '/admin/fiscal/cupos/sincronizaciones' && $method === 'POST') {
  requireAdmin();
  (new AdminFiscalCupoController())->sync();
  exit;
}
if ($route === '/admin/fiscal/cupos/paquetes' && $method === 'GET') {
  requireAdmin();
  (new AdminFiscalCupoController())->packages();
  exit;
}
if (preg_match('#^/admin/empresas/(\d+)/fiscal-cupos/asignaciones$#', $route, $m) && $method === 'GET') {
  requireAdmin();
  (new AdminFiscalCupoController())->companyAssignments((int)$m[1]);
  exit;
}
if (preg_match('#^/admin/empresas/(\d+)/fiscal-cupos/asignaciones$#', $route, $m) && $method === 'POST') {
  requireAdmin();
  (new AdminFiscalCupoController())->createAssignment((int)$m[1], $body);
  exit;
}
if (preg_match('#^/admin/fiscal/cupos/asignaciones/(\d+)/movimientos$#', $route, $m) && $method === 'GET') {
  requireAdmin();
  (new AdminFiscalCupoController())->movements((int)$m[1]);
  exit;
}
// Empresas (PROTEGIDO)
if ($route === '/onboarding/requests' && $method === 'GET') {
  requireAdmin();
  (new AdminOnboardingController())->listRequests();
  exit;
}

// PATCH /onboarding/requests/{id}
if (preg_match('#^/onboarding/requests/(\d+)$#', $route, $m) && $method === 'PATCH') {
  requireAdmin();
  (new AdminOnboardingController())->updateRequest(['id' => (int)$m[1]]);
  exit;
}

// POST /onboarding/invitations
if ($route === '/onboarding/invitations' && $method === 'POST') {
  requireAdmin();
  (new AdminOnboardingController())->createInvitation(); // <-- sin $body
  exit;
}

// GET /onboarding/invitations?email=...
if ($route === '/onboarding/invitations' && $method === 'GET') {
  requireAdmin();
  (new AdminOnboardingController())->listInvitations();
  exit;
}

if ($route === '/admin/empresas' && $method === 'GET') {
  requireAdmin();
  (new AdminEmpresaController())->list();
  exit;
}

if (preg_match('#^/admin/empresas/(\d+)/estado$#', $route, $m) && $method === 'PATCH') {
  requireAdmin();
  (new AdminEmpresaController())->setEstado((int)$m[1], $body);
  exit;
}

// GET /admin/empresas/{id}/configuracion-negocio
if (preg_match('#^/admin/empresas/(\d+)/configuracion-negocio$#', $route, $m) && $method === 'GET') {
  requireAdmin();
  (new AdminEmpresaConfiguracionController())->show((int)$m[1]);
  exit;
}

// PUT /admin/empresas/{id}/configuracion-negocio
if (preg_match('#^/admin/empresas/(\d+)/configuracion-negocio$#', $route, $m) && $method === 'PUT') {
  requireAdmin();
  (new AdminEmpresaConfiguracionController())->save((int)$m[1], $body);
  exit;
}

// Entitlements comerciales internos (PROTEGIDO, no expuesto a tenants).
if (preg_match('#^/admin/empresas/(\d+)/accesos-efectivos$#', $route, $m) && $method === 'GET') {
  requireAdmin();
  (new AdminEmpresaEntitlementController())->effectiveAccesses((int)$m[1]);
  exit;
}
if (preg_match('#^/admin/empresas/(\d+)/entitlement-excepciones$#', $route, $m) && $method === 'GET') {
  requireAdmin();
  (new AdminEmpresaEntitlementController())->listExceptions((int)$m[1]);
  exit;
}
if (preg_match('#^/admin/empresas/(\d+)/entitlement-excepciones$#', $route, $m) && $method === 'PUT') {
  requireAdmin();
  (new AdminEmpresaEntitlementController())->saveException((int)$m[1], $body);
  exit;
}
if (preg_match('#^/admin/empresas/(\d+)/entitlement-excepciones/(\d+)$#', $route, $m) && $method === 'DELETE') {
  requireAdmin();
  (new AdminEmpresaEntitlementController())->deleteException((int)$m[1], (int)$m[2]);
  exit;
}
if (preg_match('#^/admin/empresas/(\d+)/complementos/elegibles$#', $route, $m) && $method === 'GET') {
  requireAdmin();
  (new AdminEmpresaCommercialController())->eligibleCompanyComplements((int)$m[1]);
  exit;
}
if (preg_match('#^/admin/empresas/(\d+)/complementos$#', $route, $m) && $method === 'GET') {
  requireAdmin();
  (new AdminEmpresaCommercialController())->listCompanyComplements((int)$m[1]);
  exit;
}
if (preg_match('#^/admin/empresas/(\d+)/complementos/([A-Z0-9_]+)$#', $route, $m) && $method === 'PUT') {
  requireAdmin();
  (new AdminEmpresaCommercialController())->activate((int)$m[1], (string)$m[2], $body);
  exit;
}
if (preg_match('#^/admin/empresas/(\d+)/complementos/([A-Z0-9_]+)/desactivar$#', $route, $m) && $method === 'PATCH') {
  requireAdmin();
  (new AdminEmpresaCommercialController())->deactivate((int)$m[1], (string)$m[2], $body);
  exit;
}
if (preg_match('#^/admin/empresas/(\d+)/complementos/([A-Z0-9_]+)/restaurar$#', $route, $m) && $method === 'PATCH') {
  requireAdmin();
  (new AdminEmpresaCommercialController())->restore((int)$m[1], (string)$m[2], $body);
  exit;
}
if (preg_match('#^/admin/empresas/(\d+)/excepciones-internas/([A-Z0-9_]+)$#', $route, $m) && $method === 'PUT') {
  requireAdmin();
  (new AdminEmpresaCommercialController())->applyInternalException((int)$m[1], (string)$m[2], $body);
  exit;
}

// GET /admin/empresas/{id}/inventario-import/plantilla
if (preg_match('#^/admin/empresas/(\d+)/inventario-import/plantilla$#', $route, $m) && $method === 'GET') {
  requireAdmin();
  (new AdminInventoryImportController())->template((int)$m[1]);
  exit;
}

// POST /admin/empresas/{id}/inventario-import/preview
if (preg_match('#^/admin/empresas/(\d+)/inventario-import/preview$#', $route, $m) && $method === 'POST') {
  requireAdmin();
  (new AdminInventoryImportController())->preview((int)$m[1]);
  exit;
}

// POST /admin/empresas/{id}/inventario-import/confirm
if (preg_match('#^/admin/empresas/(\d+)/inventario-import/confirm$#', $route, $m) && $method === 'POST') {
  requireAdmin();
  (new AdminInventoryImportController())->confirm((int)$m[1]);
  exit;
}

// GET /admin/empresas/{id}/modulos
if (preg_match('#^/admin/empresas/(\d+)/modulos$#', $route, $m) && $method === 'GET') {
  requireAdmin();
  (new AdminEmpresaModuloController())->list((int)$m[1]);
  exit;
}

// GET /admin/empresas/{id}/usuarios
if (preg_match('#^/admin/empresas/(\d+)/usuarios$#', $route, $m) && $method === 'GET') {
  requireAdmin();
  (new AdminEmpresaUsuarioController())->list((int)$m[1]);
  exit;
}

// GET /admin/empresas/{id}/usuario-admin
if (preg_match('#^/admin/empresas/(\d+)/usuario-admin$#', $route, $m) && $method === 'GET') {
  requireAdmin();
  (new AdminEmpresaUsuarioController())->adminUser((int)$m[1]);
  exit;
}

// PUT /admin/empresas/{id}/modulos
if (preg_match('#^/admin/empresas/(\d+)/modulos$#', $route, $m) && $method === 'PUT') {
  requireAdmin();
  (new AdminEmpresaModuloController())->save((int)$m[1], $body);
  exit;
}

if (preg_match('#^/admin/empresas/(\d+)/permisos$#', $route, $m) && $method === 'GET') {
  requireAdmin();
  (new AdminEmpresaPermisoController())->list((int)$m[1]);
  exit;
}

if (preg_match('#^/admin/empresas/(\d+)/permisos$#', $route, $m) && $method === 'PUT') {
  requireAdmin();
  (new AdminEmpresaPermisoController())->save((int)$m[1], $body);
  exit;
}

if ($route === '/admin/help/admins' && $method === 'GET') {
  requireAdmin();
  (new AdminHelpController())->listAdmins();
  exit;
}

if (preg_match('#^/admin/help/tickets/(\d+)/prioridad$#', $route, $m) && $method === 'PATCH') {
  requireAdmin();
  (new AdminHelpController())->updatePrioridad(['id' => (int)$m[1]]);
  exit;
}

if (preg_match('#^/admin/help/tickets/(\d+)/asignacion$#', $route, $m) && $method === 'PATCH') {
  requireAdmin();
  (new AdminHelpController())->updateAsignacion(['id' => (int)$m[1]]);
  exit;
}
if ($route === '/admin/help/tickets' && $method === 'GET') {
  requireAdmin();
  (new AdminHelpController())->listTickets();
  exit;
}

if (preg_match('#^/admin/help/tickets/(\d+)$#', $route, $m) && $method === 'GET') {
  requireAdmin();
  (new AdminHelpController())->showTicket(['id' => (int)$m[1]]);
  exit;
}

if (preg_match('#^/admin/help/tickets/(\d+)/messages$#', $route, $m) && $method === 'POST') {
  requireAdmin();
  (new AdminHelpController())->reply(['id' => (int)$m[1]]);
  exit;
}

if (preg_match('#^/admin/help/tickets/(\d+)/estado$#', $route, $m) && $method === 'PATCH') {
  requireAdmin();
  (new AdminHelpController())->updateEstado(['id' => (int)$m[1]]);
  exit;
}

if ($route === '/admin/notifications/archive-expired' && $method === 'POST') {
  requireAdmin();
  (new AdminNotificationController())->archiveExpired();
  exit;
}

if (preg_match('#^/admin/notifications/(\d+)/reads$#', $route, $m) && $method === 'GET') {
  requireAdmin();
  (new AdminNotificationController())->reads(['id' => (int)$m[1]]);
  exit;
}

if (preg_match('#^/admin/notifications/(\d+)/archive$#', $route, $m) && $method === 'PATCH') {
  requireAdmin();
  (new AdminNotificationController())->archive(['id' => (int)$m[1]]);
  exit;
}
if ($route === '/admin/notifications' && $method === 'GET') {
  requireAdmin();
  (new AdminNotificationController())->list();
  exit;
}

if ($route === '/admin/notifications' && $method === 'POST') {
  requireAdmin();
  (new AdminNotificationController())->create();
  exit;
}

if (preg_match('#^/admin/notifications/(\d+)$#', $route, $m) && $method === 'PATCH') {
  requireAdmin();
  (new AdminNotificationController())->update(['id' => (int)$m[1]]);
  exit;
}

if (preg_match('#^/admin/notifications/(\d+)/estado$#', $route, $m) && $method === 'PATCH') {
  requireAdmin();
  (new AdminNotificationController())->setEstado(['id' => (int)$m[1]]);
  exit;
}

if ($route === '/admin/analytics/landing-visits' && $method === 'GET') {
  requireAdmin();
  (new LandingAnalyticsController())->summary();
  exit;
}

Response::json(['error' => 'NOT_FOUND', 'route' => $route], 404);
