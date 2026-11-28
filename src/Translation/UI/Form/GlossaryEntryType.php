<?php

declare(strict_types=1);

namespace App\Translation\UI\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/** @extends AbstractType<GlossaryEntryInput> */
final class GlossaryEntryType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('term', TextType::class, ['label' => 'Terme source', 'attr' => ['placeholder' => 'callback']])
            ->add('translation', TextType::class, ['label' => 'Traduction imposée', 'attr' => ['placeholder' => 'callback']]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => GlossaryEntryInput::class]);
    }
}
