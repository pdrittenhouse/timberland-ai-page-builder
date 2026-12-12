import pathlib, tempfile, unittest, shutil, os
from unittest.mock import patch
from installed_build_input import inventory, prepared_framework

VP='vendor/example-vendor/example-framework'

class InstalledBuildInputTest(unittest.TestCase):
    def setUp(self):
        self.temporary=tempfile.TemporaryDirectory(prefix='installed-build-control-');self.addCleanup(self.temporary.cleanup)
        self.root=pathlib.Path(self.temporary.name).resolve();self.source=self.root/'installed';self.source.mkdir();(self.source/'entry.js').write_text('actual installed source');(self.source/'.env.example').write_text('SAFE=example')
        self.parent=self.root/'parent';(self.parent/'vendor/example-vendor').mkdir(parents=True);self.link=self.parent/VP;self.link.symlink_to(self.source,target_is_directory=True)
        self.cache=self.root/'cache';self.cache.mkdir()
    def test_exact_physical_input_and_separate_cache(self):
        before=inventory(self.source)
        with prepared_framework(self.source,self.parent,self.cache,'installed-package',vendor_path=VP)as(staged,receipt):
            self.assertEqual(before,inventory(staged));self.assertEqual(self.link.resolve(),staged)
            self.assertEqual((staged/'node_modules').resolve(),self.cache);self.assertTrue(receipt['exact_sets_bytes_modes']);self.assertFalse(receipt['source_checkout_used_for_code']);self.assertEqual(receipt['input_role'],'installed-package');self.assertEqual(receipt['source_tree_sha256'],receipt['staged_tree_sha256'])
        self.assertEqual(inventory(self.source),before);self.assertEqual(self.link.resolve(),self.source);self.assertFalse(staged.exists())
    def test_receipt_flag_follows_the_selected_input_role(self):
        for role,expected in [('installed-package',False),('runtime-projection',False),('source-checkout',True)]:
            with self.subTest(role=role),prepared_framework(self.source,self.parent,self.cache,role,vendor_path=VP)as(staged,receipt):
                self.assertIs(receipt['source_checkout_used_for_code'],expected);self.assertEqual(receipt['input_role'],role)
            self.assertEqual(self.link.resolve(),self.source)
    def test_vendor_path_is_required_not_defaulted(self):
        with self.assertRaises(TypeError):
            with prepared_framework(self.source,self.parent,self.cache,'installed-package'):self.fail('vendor_path must not default')
    def test_unknown_or_missing_role_is_refused_before_rebinding(self):
        with self.assertRaisesRegex(RuntimeError,'Unknown framework input role'):
            with prepared_framework(self.source,self.parent,self.cache,'checkout',vendor_path=VP):self.fail('unknown role accepted')
        with self.assertRaises(TypeError):
            with prepared_framework(self.source,self.parent,self.cache,vendor_path=VP):self.fail('role must not default')
        self.assertEqual(self.link.resolve(),self.source)
    def test_compile_failure_restores_link_and_removes_projection(self):
        with self.assertRaisesRegex(RuntimeError,'intentional compile failure'):
            with prepared_framework(self.source,self.parent,self.cache,'installed-package',vendor_path=VP)as(staged,receipt):raise RuntimeError('intentional compile failure')
        self.assertEqual(self.link.resolve(),self.source);self.assertFalse(staged.exists())
    def test_corrupted_bytes_modes_and_extra_files_are_refused_before_rebinding(self):
        original=shutil.copytree
        for kind in ['bytes','mode','extra']:
            def damaged(source,destination,**kwargs):
                result=original(source,destination,**kwargs)
                if kind=='bytes':(destination/'entry.js').write_text('corrupt')
                elif kind=='mode':os.chmod(destination/'entry.js',0o700)
                else:(destination/'extra.js').write_text('extra')
                return result
            with self.subTest(kind=kind),patch('installed_build_input.shutil.copytree',side_effect=damaged):
                with self.assertRaisesRegex(RuntimeError,'bytes/modes changed'):
                    with prepared_framework(self.source,self.parent,self.cache,'installed-package',vendor_path=VP):self.fail('corrupted input must never be yielded')
            self.assertEqual(self.link.resolve(),self.source)
    def test_source_symlink_is_refused(self):
        (self.source/'escape').symlink_to(self.root/'outside')
        with self.assertRaisesRegex(RuntimeError,'must be physical'):
            with prepared_framework(self.source,self.parent,self.cache,'installed-package',vendor_path=VP):self.fail('source link accepted')
    def test_existing_physical_install_is_never_replaced(self):
        self.link.unlink();self.link.mkdir()
        with self.assertRaisesRegex(RuntimeError,'explicit framework link'):
            with prepared_framework(self.source,self.parent,self.cache,'installed-package',vendor_path=VP):self.fail('physical install replaced')
        self.assertTrue(self.link.is_dir());self.assertFalse(self.link.is_symlink())

if __name__=='__main__':unittest.main()
