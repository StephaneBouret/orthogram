<?php

use App\Entity\User;
use App\Kernel;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Dotenv\Dotenv;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$_SERVER['APP_ENV'] = $_ENV['APP_ENV'] = 'test';
$url = getenv('DATABASE_URL');
(new Dotenv())->bootEnv(dirname(__DIR__, 2).'/.env');
$_SERVER['DATABASE_URL'] = $_ENV['DATABASE_URL'] = $url;

$kernel = new Kernel('test', true);
$kernel->boot();
$em = $kernel->getContainer()->get('doctrine')->getManager();
if (!$em instanceof EntityManagerInterface) {
    throw new LogicException('Doctrine ORM requis.');
}
$name = $em->getConnection()->fetchOne('SELECT DATABASE()');
if ($argv[1] !== $name || !preg_match('/^orthogram_training_2d_[a-f0-9]{16}_test$/D', $name)) {
    throw new LogicException('Base de recette isolée requise.');
}
$client = new KernelBrowser($kernel);
$client->catchExceptions(false);
$client->loginUser($em->find(User::class, (int) $argv[2]));
$page = $client->request('GET', '/entrainement/exercices/'.$argv[3]);
$form = $page->selectButton('Vérifier mes réponses')->form();
if (!isset($argv[4])) {
    echo $form['form[submission]']->getValue();

    return;
}
// Each client has its own session and CSRF token. Both send the same issued copy.
$form['form[submission]'] = $argv[4];
$result = $client->submit($form);
if (200 !== $client->getResponse()->getStatusCode()) {
    throw new RuntimeException('Échec de la soumission : '.$client->getResponse()->getStatusCode());
}
echo $result->filter('#training-score')->text();
