<?php

namespace App\Form;

use App\Entity\Arch;
use App\Entity\FlavorDisk;
use App\Entity\Hypervisor;
use App\Entity\OperatingSystem;
use Doctrine\ORM\EntityRepository;
use SortDirection;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\SubmitType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\Extension\Core\Type\UrlType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\File;


class OperatingSystemType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('name', TextType::class)
            ->add('imageUrl', UrlType::class, [
                'label' => 'Image URL',
                'help' => 'Provide either an image URL or upload a file, but not both.',
                'required' => false,
                'attr' => [
                    'placeholder' => 'https://example.com/path/to/image.qcow2'
                ]
            ])
            ->add('image_Filename', TextType::class, [
                'required' => false,
                // SECURITY FIX (H3): plain filenames only — path separators
                // and ".." would enable path traversal in the lab export.
                'constraints' => [
                    new \Symfony\Component\Validator\Constraints\Regex([
                        'pattern' => '/^([A-Za-z0-9][A-Za-z0-9._-]*)?$/s',
                        'message' => 'Invalid image filename: only letters, digits, dots, dashes and underscores are allowed.',
                    ]),
                ],
            ])
            ->add('hypervisor', EntityType::class, [
                'class' => Hypervisor::class,
                'placeholder' => 'Select an hypervisor...',
                'choice_label' => 'name',
                'query_builder' => function (EntityRepository $er) {
                    return $er->createQueryBuilder('h')
                        ->orderBy('h.name', SortDirection::Ascending);
                }
            ])
            ->add('uploaded_filename', HiddenType::class, [
                'mapped' => false, // Géré manuellement dans le contrôleur
                'required' => false
            ])
            ->add('original_filename', HiddenType::class, [
                'mapped' => false,
                'required' => false
            ])
            ->add('imageFilename', FileType::class, [
                'label' => 'Upload Image File',
                'required' => false,
                'mapped' => false,
                'attr' => [
                    'accept' => '.qcow2'
                ],
                'constraints' => [
                    new File([
                        'mimeTypes' => [
                            'application/octet-stream',
                            'application/x-qemu-disk',
                        ],
                        'mimeTypesMessage' => 'Please upload a valid disk image file.',
                    ])
                ],
            ])
            ->add('arch', EntityType::class, [
                'class' => Arch::class,
                'choice_label' => 'name',
                'required' => true,
                'label' => 'Architecture',
                'placeholder' => 'Select architecture...',
                'attr' => [
                    'class' => 'form-select'
                ],
                'query_builder' => function (EntityRepository $er) {
                    return $er->createQueryBuilder('a')
                        ->orderBy('a.name', SortDirection::Ascending);
                },
                'preferred_choices' => function ($arch) {
                    return $arch->getName() === 'x86_64';
                }
            ])
            ->add('flavorDisk', EntityType::class, [
                'class' => FlavorDisk::class,
                'choice_label' => function(FlavorDisk $flavorDisk) {
                    return $flavorDisk->getName() . ' (' . $flavorDisk->getDisk() . ' MB)';
                },
                'required' => false,
                'label' => 'Disk Flavor',
                'placeholder' => 'Select a disk flavor (optional)...',
                'attr' => [
                    'class' => 'form-select'
                ]
            ])
            ->add('directory', DirectoryChoiceType::class, [
                'label' => 'Directory',
            ])
            ->add('description', TextareaType::class, [
                'required' => false,
                'label' => 'Description',
                'attr' => [
                    'placeholder' => 'Brief description of this operating system...',
                    'rows' => 3,
                    'maxlength' => 500
                ],
                'help' => 'Optional description (max 500 characters)'
            ])
            ->add('submit', SubmitType::class)
        ;
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => OperatingSystem::class,
        ]);
    }
}
