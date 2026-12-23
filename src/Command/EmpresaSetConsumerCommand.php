<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\Empresa;
use App\Repository\ApiClientRepository;
use App\Repository\EmpresaRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Pasa una empresa a otro sistema: app:empresa:set-consumer 20610043098 zcontable
 *
 * Desde ese momento solo el sistema nuevo puede operarla. Si el destino tiene token propio, la empresa
 * toma su tenant (los comprobantes nuevos se identifican con él); los ya emitidos conservan el suyo.
 */
class EmpresaSetConsumerCommand extends Command
{
    protected static $defaultName = 'app:empresa:set-consumer';

    private EmpresaRepository $empresas;
    private ApiClientRepository $clients;
    private EntityManagerInterface $em;

    public function __construct(EmpresaRepository $empresas, ApiClientRepository $clients, EntityManagerInterface $em)
    {
        parent::__construct();
        $this->empresas = $empresas;
        $this->clients = $clients;
        $this->em = $em;
    }

    protected function configure(): void
    {
        $this
            ->setDescription('Asigna una empresa a un sistema (tukifac, zcontable, ...)')
            ->addArgument('ruc', InputArgument::REQUIRED, 'RUC de la empresa')
            ->addArgument('consumer', InputArgument::REQUIRED, 'Sistema destino (slug)')
            ->addOption('keep-tenant', null, InputOption::VALUE_NONE, 'No cambiar el tenant_id/tenant_slug de la empresa');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $ruc = trim((string) $input->getArgument('ruc'));
        $consumer = strtolower(trim((string) $input->getArgument('consumer')));

        $empresa = $this->empresas->findByRuc($ruc);
        if ($empresa === null) {
            $io->error(sprintf('No existe la empresa %s.', $ruc));

            return Command::FAILURE;
        }
        $client = $consumer === Empresa::DEFAULT_CONSUMER ? null : $this->clients->findBySlug($consumer);
        if ($consumer !== Empresa::DEFAULT_CONSUMER && $client === null) {
            $io->error(sprintf('No existe el sistema «%s». Créelo primero con app:api-client create.', $consumer));

            return Command::FAILURE;
        }

        $before = $empresa->getConsumer();
        $empresa->setConsumer($consumer);
        if ($client !== null && !$input->getOption('keep-tenant')) {
            $empresa->setTenantId($client->getTenantId());
            $empresa->setTenantSlug($client->getTenantSlug());
        }
        $this->em->flush();

        $io->success(sprintf('Empresa %s: %s → %s.', $ruc, $before, $consumer));

        return Command::SUCCESS;
    }
}
