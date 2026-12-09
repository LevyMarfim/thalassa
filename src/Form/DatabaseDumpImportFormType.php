<?php

declare(strict_types=1);

namespace App\Form;

use App\Dto\DatabaseDumpImport;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\Extension\Core\Type\PasswordType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\File;
use Symfony\Component\Validator\Constraints\IsTrue;
use Symfony\Component\Validator\Constraints\NotBlank;

final class DatabaseDumpImportFormType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('file', FileType::class, [
                'label' => 'Database dump',
                'attr' => ['accept' => '.dump,application/octet-stream'],
                'constraints' => [
                    new NotBlank(message: 'Please choose a database dump.'),
                    new File(
                        maxSize: '64M',
                        // pg_dump's custom format has no registered media type;
                        // finfo reports it as application/octet-stream.
                        extensions: [
                            'dump' => ['application/octet-stream'],
                        ],
                        extensionsMessage: 'Please upload a database dump created by Thalassa.',
                        mimeTypesMessage: 'Please upload a database dump created by Thalassa.',
                    ),
                ],
            ])
            ->add('currentPassword', PasswordType::class, [
                'label' => 'Current password',
                'attr' => ['autocomplete' => 'current-password'],
                'help' => 'Confirm your password before replacing the entire database.',
                'constraints' => [
                    new NotBlank(message: 'Enter your current password to confirm the restore.'),
                ],
            ])
            ->add('confirm', CheckboxType::class, [
                'label' => 'I understand that restoring this file replaces the entire database.',
                'constraints' => [
                    new IsTrue(message: 'Confirm that the restore replaces the entire database.'),
                ],
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => DatabaseDumpImport::class,
        ]);
    }
}
