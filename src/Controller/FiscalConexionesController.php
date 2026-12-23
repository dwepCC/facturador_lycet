<?php

declare(strict_types=1);

namespace App\Controller;

use App\Util\FiscalUiAssets;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Annotation\Route;
use Symfony\Component\Security\Core\Security;

/**
 * Conexiones: sistemas (ERP) que usan este facturador, sus códigos de enlace y los traspasos de RUC
 * pendientes de aprobar (panel fiscal admin).
 */
class FiscalConexionesController
{
    /**
     * @Route("/dashboard/conexiones", name="fiscal_conexiones")
     */
    public function index(Request $request, Security $security): Response
    {
        $apiBase = $request->getSchemeAndHttpHost() . $request->getBasePath() . '/api/v1/fiscal';
        $user = $security->getUser();
        $username = $user !== null ? $user->getUserIdentifier() : '';
        $content = file_get_contents(__DIR__ . '/../../views/fiscal_conexiones.html');
        $content = str_replace(
            ['__API_BASE__', '__USERNAME__', '__FISCAL_CSS__', '__DASH_NAV__', '__PUBLIC_URL__'],
            [
                htmlspecialchars($apiBase, ENT_QUOTES),
                htmlspecialchars($username, ENT_QUOTES),
                htmlspecialchars(FiscalUiAssets::stylesheetHref(), ENT_QUOTES),
                FiscalUiAssets::dashNavHtml('conexiones'),
                htmlspecialchars($request->getSchemeAndHttpHost() . $request->getBasePath(), ENT_QUOTES),
            ],
            $content
        );

        return new Response($content, 200, ['Content-Type' => 'text/html; charset=utf-8']);
    }
}
