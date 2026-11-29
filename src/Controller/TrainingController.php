<?php

namespace App\Controller;

use App\Repository\TrainingExerciseRepository;
use App\Security\Voter\CourseVoter;
use App\Services\FillBlanksPlayer;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\HttpFoundation\Request;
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
            'exercises' => $rows,
        ]);
    }

    #[Route('/entrainement/exercices/{id}', name: 'app_training_exercise', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    public function exercise(string $id, Request $request, TrainingExerciseRepository $exercises, FillBlanksPlayer $player): Response
    {
        $exercise = $exercises->publishedExercise($id) ?? throw $this->createNotFoundException('Exercice introuvable.');
        $worksheet = $player->worksheet($exercise->getSentences());
        $builder = $this->createFormBuilder(null, [
            'csrf_token_id' => 'training_exercise_'.$id,
            'action' => $this->generateUrl('app_training_exercise', ['id' => $id]),
        ]);
        foreach ($worksheet as $sentence) {
            foreach ($sentence as $part) {
                if (isset($part['field'])) {
                    $builder->add($part['field'], TextType::class, ['required' => false, 'trim' => false]);
                }
            }
        }
        $form = $builder->getForm()->handleRequest($request);
        $view = [
            'id' => $id, 'title' => $exercise->getTitle(), 'instruction' => $exercise->getInstruction(),
            'section' => $exercise->getSection(),
        ];
        if ($request->isMethod('POST')) {
            if (!$form->isSubmitted() || !$form->isValid()) {
                throw $this->createAccessDeniedException('Formulaire invalide. Rouvrez l’exercice pour réessayer.');
            }
            $view['result'] = $player->correct($exercise->getSentences(), $form->getData());
            $course = $exercise->getRevisionCourse();
            if ($course?->isPublished() && $this->isGranted(CourseVoter::VIEW, $course)) {
                $view['courseUrl'] = $this->generateUrl('app_course_show', [
                    'programSlug' => $course->getSection()?->getProgram()?->getSlug(),
                    'sectionSlug' => $course->getSection()?->getSlug(), 'courseSlug' => $course->getSlug(),
                ]);
            }
        } else {
            $view += ['sentences' => $worksheet, 'form' => $form->createView()];
        }

        return $this->render('training/exercise.html.twig', $view, new Response(headers: ['Cache-Control' => 'private, no-store']));
    }
}
