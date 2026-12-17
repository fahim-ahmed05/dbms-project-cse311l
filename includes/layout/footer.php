        <?php if (current_user()): ?>
        </main>
    </div><!-- /.app-main -->
</div><!-- /.app-shell -->
        <?php else: ?>
</main>
        <?php endif; ?>
<script src="<?= e(asset('assets/js/app.js')) ?>"></script>
</body>
</html>
