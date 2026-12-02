<?php

namespace App\Controller\Admin;

use App\Entity\Sections;
use App\Entity\TrainingExercise;
use App\Form\FillBlanksSentenceType;
use App\Repository\TrainingExerciseRepository;
use App\Services\FillBlanksDocument;
use Doctrine\ORM\EntityManagerInterface;
use EasyCorp\Bundle\EasyAdminBundle\Attribute\AdminRoute;
use EasyCorp\Bundle\EasyAdminBundle\Config\Action;
use EasyCorp\Bundle\EasyAdminBundle\Config\Actions;
use EasyCorp\Bundle\EasyAdminBundle\Config\Assets;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Context\AdminContext;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractCrudController;
use EasyCorp\Bundle\EasyAdminBundle\Field\AssociationField;
use EasyCorp\Bundle\EasyAdminBundle\Field\ChoiceField;
use EasyCorp\Bundle\EasyAdminBundle\Field\CollectionField;
use EasyCorp\Bundle\EasyAdminBundle\Field\Field;
use EasyCorp\Bundle\EasyAdminBundle\Field\IntegerField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextareaField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Validator\Constraints\NotNull;

/** @extends AbstractCrudController<TrainingExercise> */
#[IsGranted('ROLE_ADMIN')]
class TrainingExerciseCrudController extends AbstractCrudController
{
    public function __construct(private readonly TrainingExerciseRepository $exercises)
    {
    }

    public static function getEntityFqcn(): string
    {
        return TrainingExercise::class;
    }

    public function configureCrud(Crud $crud): Crud
    {
        return $crud->setEntityPermission('ROLE_ADMIN')
            ->setEntityLabelInSingular('Exercice à trous')
            ->setEntityLabelInPlural('Exercices à trous')
            ->setPageTitle(Crud::PAGE_DETAIL, 'Prévisualiser l’exercice')
            ->setDefaultSort(['position' => 'ASC', 'id' => 'ASC'])
            ->showEntityActionsInlined()
            ->addFormTheme('admin/training_exercise/form_theme.html.twig');
    }

    public function configureAssets(Assets $assets): Assets
    {
        return $assets->addJsFile('js/admin_training_exercise.js');
    }

    public function configureActions(Actions $actions): Actions
    {
        $import = Action::new('importFile', 'Importer un fichier', 'fa fa-file-import')
            ->createAsGlobalAction()->linkToCrudAction('importFile');
        $replace = Action::new('replaceFile', 'Réimporter un fichier')->linkToCrudAction('replaceFile');
        $preview = static fn (Action $action): Action => $action->setLabel('Prévisualiser');

        return $actions->add(Crud::PAGE_INDEX, $import)
            ->add(Crud::PAGE_INDEX, Action::DETAIL)->update(Crud::PAGE_INDEX, Action::DETAIL, $preview)
            ->add(Crud::PAGE_EDIT, Action::DETAIL)->update(Crud::PAGE_EDIT, Action::DETAIL, $preview)
            ->add(Crud::PAGE_DETAIL, $replace);
    }

    public function configureFields(string $pageName): iterable
    {
        yield TextField::new('title', 'Titre')->setFormTypeOptions(['trim' => false, 'empty_data' => '']);
        yield AssociationField::new('section', 'Section')->setRequired(true);
        yield AssociationField::new('revisionCourse', 'Cours de révision')->setRequired(false)->hideOnIndex();
        yield TextareaField::new('instruction', 'Consigne')->setFormTypeOptions(['trim' => false, 'empty_data' => ''])->hideOnIndex();
        yield IntegerField::new('position', 'Position')->setRequired(true)->hideWhenCreating();
        yield ChoiceField::new('published', 'Publication')->onlyOnForms()->setChoices(['Brouillon' => false, 'Publié' => true])
            ->renderAsNativeWidget()->setFormTypeOption('placeholder', false);
        yield TextField::new('publicationLabel', 'Publication')->hideOnForm()->setSortable(false);
        yield CollectionField::new('sentences', 'Phrases')->onlyOnForms()
            ->setEntryType(FillBlanksSentenceType::class)->setColumns(12)
            ->setFormTypeOption('error_bubbling', false)
            ->setEntryToStringMethod(static function (mixed $sentence): string {
                $parts = [];
                foreach ($sentence['segments'] ?? [] as $part) {
                    $parts[] = $part['text'] ?? '___';
                }

                return implode('', $parts) ?: 'Nouvelle phrase';
            })
            ->setHelp('Saisissez les segments dans l’ordre de lecture. Conservez les espaces et la ponctuation dans le texte.');
        yield Field::new('sentences', 'Phrases')->onlyOnDetail()
            ->setTemplatePath('admin/training_exercise/preview.html.twig');
    }

    public function persistEntity(EntityManagerInterface $entityManager, object $entityInstance): void
    {
        $section = $entityInstance->getSection();
        \assert(null !== $section);
        $this->exercises->saveInSection($entityInstance, $section);
    }

    public function updateEntity(EntityManagerInterface $entityManager, object $entityInstance): void
    {
        $this->exercises->saveEditedExercise($entityInstance);
    }

    #[AdminRoute(path: '/importer', name: 'import_file', options: ['methods' => ['GET', 'POST']])]
    public function importFile(Request $request): Response
    {
        return $this->import($request, new TrainingExercise());
    }

    #[AdminRoute(path: '/{entityId}/reimporter', name: 'replace_file', options: ['methods' => ['GET', 'POST']])]
    public function replaceFile(AdminContext $context, Request $request): Response
    {
        $exercise = $context->getEntity()->getInstance();
        if (!$exercise instanceof TrainingExercise) {
            throw $this->createNotFoundException();
        }

        return $this->import($request, $exercise);
    }

    private function import(Request $request, TrainingExercise $exercise): Response
    {
        $form = $this->createFormBuilder(['section' => $exercise->getSection()])
            ->add('document', FileType::class, [
                'label' => 'Fichier JSON', 'attr' => ['accept' => '.json,application/json'],
                'constraints' => [new NotNull(message: 'Choisissez un fichier JSON.')],
            ])
            ->add('section', EntityType::class, [
                'label' => 'Section', 'class' => Sections::class, 'choice_label' => 'adminLabel',
                'placeholder' => 'Choisir la section', 'constraints' => [new NotNull(message: 'Choisissez une section.')],
            ])
            ->getForm()->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            try {
                $data = FillBlanksDocument::read($form->get('document')->getData()->getContent());
                $exercise->setTitle($data['title']);
                $exercise->setInstruction($data['instruction']);
                $exercise->setSentences($data['sentences']);
                $this->exercises->saveInSection($exercise, $form->get('section')->getData());

                return $this->redirectToRoute('admin_training_exercise_detail', ['entityId' => $exercise->getId()]);
            } catch (\InvalidArgumentException $error) {
                $form->get('document')->addError(new FormError($error->getMessage()));
            }
        }

        return $this->render('admin/training_exercise/import.html.twig', ['form' => $form, 'exercise' => $exercise]);
    }
}
