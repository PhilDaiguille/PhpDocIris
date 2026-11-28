<?php

declare(strict_types=1);

namespace App\Translation\UI\Form;

use Symfony\Component\Form\AbstractType;
use App\Translation\Domain\Entity\GlossaryKind;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/** @extends AbstractType<GlossaryEntryInput> */
final class GlossaryEntryType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('kind', EnumType::class, [
                'class' => GlossaryKind::class,
                'label' => 'Type',
                'choice_label' => static fn (GlossaryKind $kind): string => match ($kind) {
                    GlossaryKind::Term => 'Terme source → traduction imposée (envoyé au modèle)',
                    GlossaryKind::Forbidden => 'Formulation interdite → remplacement (signalé à la revue)',
                },
            ])
            ->add('term', TextType::class, ['label' => 'Terme source / formulation interdite', 'attr' => ['placeholder' => 'callback']])
            ->add('translation', TextType::class, ['label' => 'Traduction / remplacement', 'attr' => ['placeholder' => 'retrollamada']]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => GlossaryEntryInput::class]);
    }
}
