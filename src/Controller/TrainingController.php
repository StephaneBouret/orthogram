<?php

namespace App\Controller;

use App\Repository\TrainingExerciseRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
final class TrainingController extends AbstractController
{
    #[Route('/entrainement', name: 'app_training_index', methods: ['GET'])]
    public function index(): Response
    {
        return $this->render('training/index.html.twig');
    }

    #[Route('/entrainement/exercices', name: 'app_training_exercises', methods: ['GET'])]
    public function exercises(TrainingExerciseRepository $exercises): Response
    {
        return $this->render('training/exercises.html.twig', ['sections' => $exercises->publishedModules()]);
    }

    #[Route('/entrainement/exercices/modules/{id}', name: 'app_training_exercises_module', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function module(string $id, TrainingExerciseRepository $exercises): Response
    {
        $rows = $exercises->publishedTitles($id);
        if ([] === $rows) {
            throw $this->createNotFoundException('Module introuvable.');
        }

        return $this->render('training/exercises.html.twig', [
            'sectionName' => $rows[0]['sectionName'],
            'titles' => array_column($rows, 'title'),
        ]);
    }
}
