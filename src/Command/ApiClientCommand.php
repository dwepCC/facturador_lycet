<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\ApiClient;
use App\Repository\ApiClientRepository;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Sistemas que consumen el facturador con token propio (zcontable, etc.).
 *
 *   app:api-client:create zcontable --name="ERP del estudio"   (muestra el token una sola vez)
 *   app:api-client:list
 *   app:api-client:rotate zcontable                             (token nuevo; el anterior deja de servir)
 *   app:api-client:disable zcontable [--enable]
 */
class ApiClientCommand extends Command
{
    protected static $defaultName = 'app:api-client';

    private ApiClientRepository $clients;

    public function __construct(ApiClientRepository $clients)
    {
        parent::__construct();
        $this->clients = $clients;
    }

    protected function configure(): void
    {
        $this
            ->setDescription('Administra los sistemas con token propio: create | list | rotate | disable')
            ->addArgument('action', InputArgument::REQUIRED, 'create | list | rotate | disable')
            ->addArgument('slug', InputArgument::OPTIONAL, 'Identificador del sistema (minúsculas, p. ej. zcontable)')
            ->addOption('name', null, InputOption::VALUE_REQUIRED, 'Nombre descriptivo')
            ->addOption('webhook-url', null, InputOption::VALUE_REQUIRED, 'Dirección donde se avisa el estado de los comprobantes (opcional)')
            ->addOption('webhook-key', null, InputOption::VALUE_REQUIRED, 'Clave con la que se firma el aviso (opcional)')
            ->addOption('enable', null, InputOption::VALUE_NONE, 'Con disable: vuelve a habilitar el sistema');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $action = (string) $input->getArgument('action');
        $slug = (string) $input->getArgument('slug');

        try {
            switch ($action) {
                case 'list':
                    return $this->list($io);
                case 'create':
                    return $this->create($io, $slug, $input);
                case 'rotate':
                    return $this->rotate($io, $slug);
                case 'disable':
                    return $this->disable($io, $slug, (bool) $input->getOption('enable'));
            }
        } catch (\InvalidArgumentException $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }
        $io->error('Acción desconocida. Use: create | list | rotate | disable');

        return Command::FAILURE;
    }

    public static function newToken(): string
    {
        return 'fct_' . bin2hex(random_bytes(24));
    }

    private function list(SymfonyStyle $io): int
    {
        $rows = [];
        foreach ($this->clients->findAllOrdered() as $c) {
            $rows[] = [
                $c->getSlug(),
                $c->getName(),
                $c->getTenantId(),
                $c->isEnabled() ? 'sí' : 'NO',
                $c->getWebhookUrl() ?? '—',
                $c->getLastUsedAt() ? $c->getLastUsedAt()->format('Y-m-d H:i') : 'nunca',
            ];
        }
        $io->note('El sistema histórico (tukifac) entra con CLIENT_TOKEN y no figura aquí.');
        $io->table(['Sistema', 'Nombre', 'tenant_id', 'Activo', 'Aviso (webhook)', 'Último uso'], $rows);

        return Command::SUCCESS;
    }

    private function create(SymfonyStyle $io, string $slug, InputInterface $input): int
    {
        $slug = ApiClient::normalizeSlug($slug);
        if ($slug === 'tukifac') {
            throw new \InvalidArgumentException('«tukifac» está reservado para el sistema histórico.');
        }
        if ($this->clients->findBySlug($slug) !== null) {
            throw new \InvalidArgumentException(sprintf('Ya existe el sistema «%s». Use rotate para generar otro token.', $slug));
        }
        $token = self::newToken();
        $client = new ApiClient($slug, (string) ($input->getOption('name') ?: $slug), ApiClient::hashToken($token));
        $client->setWebhookUrl($input->getOption('webhook-url'));
        $client->setWebhookKey($input->getOption('webhook-key'));
        $this->clients->save($client);

        $io->success(sprintf('Sistema «%s» creado (tenant_id %d).', $slug, $client->getTenantId()));
        $io->writeln('TOKEN (se muestra una sola vez, guárdelo en los ajustes del sistema):');
        $io->writeln($token);
        $io->newLine();

        return Command::SUCCESS;
    }

    private function rotate(SymfonyStyle $io, string $slug): int
    {
        $client = $this->clients->findBySlug($slug);
        if ($client === null) {
            throw new \InvalidArgumentException(sprintf('No existe el sistema «%s».', $slug));
        }
        $token = self::newToken();
        $client->setTokenHash(ApiClient::hashToken($token));
        $this->clients->save($client);

        $io->success(sprintf('Token de «%s» renovado: el anterior ya no sirve.', $client->getSlug()));
        $io->writeln($token);
        $io->newLine();

        return Command::SUCCESS;
    }

    private function disable(SymfonyStyle $io, string $slug, bool $enable): int
    {
        $client = $this->clients->findBySlug($slug);
        if ($client === null) {
            throw new \InvalidArgumentException(sprintf('No existe el sistema «%s».', $slug));
        }
        $client->setEnabled($enable);
        $this->clients->save($client);
        $io->success(sprintf('Sistema «%s» %s.', $client->getSlug(), $enable ? 'habilitado' : 'deshabilitado: su token ya no sirve'));

        return Command::SUCCESS;
    }
}
